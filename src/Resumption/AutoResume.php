<?php

declare(strict_types=1);

namespace Anthropic\Resumption;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Schema\EmptyObjects;
use Closure;
use Http\Discovery\Psr17Factory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * Finishes the Messages turns that stop early, as `Factory::withAutoResume()` sets it up: when a response stops at
 * `max_tokens`, at the server timeout or with `pause_turn` and gives a resumption token, the next request carries the
 * turn on, and the caller gets one reply, streamed or not.
 *
 * It runs around the client's retries, unlike a middleware, which runs inside them: each resuming request is retried by
 * itself, and one that fails for good is the caller's error, never a new start of a turn already paid for.
 *
 * @internal
 */
class AutoResume
{
    public const BETA = 'resumption-2026-10-08';

    /**
     * @param  int|null  $maxResumes  the most times one turn is resumed, null for as often as the check says
     * @param  (Closure(PausedTurn): bool)|null  $shouldResume
     */
    public function __construct(
        public readonly ?int $maxResumes,
        private readonly ?Closure $shouldResume = null,
    ) {
        if ($maxResumes === null && $shouldResume === null) {
            throw new InvalidArgumentException('withAutoResume() needs a limit: the most times to resume one turn, a check of your own, or both.');
        }

        if ($maxResumes !== null && $maxResumes < 0) {
            throw new InvalidArgumentException('withAutoResume() takes 0 or more resumes.');
        }
    }

    /**
     * @param  Closure(RequestInterface): ResponseInterface  $send  one request, with its retries
     * @param  Closure(ResponseInterface): void  $check  throws the error of a resuming request that a stream's reader is waiting on
     */
    public function send(RequestInterface $request, Closure $send, Closure $check): ResponseInterface
    {
        $body = $request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/messages') ? self::body($request) : null;

        // A thread's request resumes another way: the API holds the blocks. A refusal's credit token comes from a turn
        // without resumption, and the API takes it from one only.
        if ($body === null || isset($body->thread) || isset($body->fallback_credit_token)) {
            return $send($request);
        }

        $request = self::withBeta($request);

        if (! property_exists($body, 'resumption') && ! self::continuesAPausedTurn($body)) {
            $body->resumption = (object) ['type' => 'enabled'];
            $request = self::withBody($request, $body);
        }

        $resumption = $body->resumption ?? null;
        unset($body);

        if (! $resumption instanceof stdClass || ($resumption->type ?? null) !== 'enabled') {
            return $send($request);
        }

        $request = $request->withHeader('Accept-Encoding', 'identity');
        $response = $send($request);

        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $turn = new Turn;
        $resume = fn (): ResponseInterface => $send($this->resuming($request, $turn));

        if (str_contains(strtolower($response->getHeaderLine('Content-Type')), 'event-stream')) {
            $stream = new ResumedStream($response, $turn, fn (): bool => $this->wants($turn, $request), function () use ($resume, $check): ResponseInterface {
                $response = $resume();
                $check($response);

                return $response;
            });

            return $response->withBody($stream)->withoutHeader('Content-Length');
        }

        return $this->whole($response, $turn, $request, $resume);
    }

    /**
     * The turn as one response, without a stream.
     *
     * @param  Closure(): ResponseInterface  $resume
     */
    private function whole(ResponseInterface $response, Turn $turn, RequestInterface $request, Closure $resume): ResponseInterface
    {
        while (true) {
            $body = $response->getBody();
            $raw = $body->isSeekable() ? (string) $body : $body->getContents();
            $response = $response->withBody((new Psr17Factory)->createStream($raw));
            $message = json_decode($raw);

            if (! $message instanceof stdClass || ! is_array($message->content ?? null)) {
                return $response;
            }

            $turn->join($message, $response);

            if (! $this->wants($turn, $request)) {
                break;
            }

            $response = $resume();

            if ($response->getStatusCode() !== 200) {
                return $response;
            }
        }

        // a turn of one response goes as it came
        return $turn->isResumed()
            ? $response->withBody((new Psr17Factory)->createStream(self::encode($turn->message)))->withoutHeader('Content-Length')->withoutHeader('Content-Encoding')
            : $response;
    }

    /**
     * Whether to resume the turn from where it stopped, which then counts as a resume.
     */
    private function wants(Turn $turn, RequestInterface $request): bool
    {
        if ($turn->token() === null || ($this->maxResumes !== null && array_sum($turn->resumes()) >= $this->maxResumes)) {
            return false;
        }

        if ($this->shouldResume !== null && ! ($this->shouldResume)($this->paused($turn, $request))) {
            return false;
        }

        $turn->resumed();

        return true;
    }

    private function paused(Turn $turn, RequestInterface $request): PausedTurn
    {
        $json = self::encode($turn->message);

        /** @var array<string, mixed> $message */
        $message = json_decode($json, true);
        $message['content'] = EmptyObjects::inputs(is_array($message['content'] ?? null) ? $message['content'] : [], $json);

        $resuming = $this->resuming($request, $turn);

        /** @var array<string, mixed> $parameters */
        $parameters = EmptyObjects::decode((string) $resuming->getBody());
        $streamed = ($parameters['stream'] ?? null) === true;
        unset($parameters['stream']);
        $parameters['betas'] = self::betas($resuming);

        return new PausedTurn(
            /** @phpstan-ignore argument.type (the API's shape) */
            CreateResponse::from($message, MetaInformation::from($turn->response?->getHeaders() ?? [])),
            $parameters,
            $turn->resumes(),
            $streamed,
        );
    }

    /**
     * The request that carries the turn on. It's made from the first one each time, so only the turn's blocks are held.
     */
    private function resuming(RequestInterface $request, Turn $turn): RequestInterface
    {
        return self::withBody($request, $turn->continued(self::body($request) ?? new stdClass));
    }

    /**
     * Whether the messages end in a turn that was paused without a token: with resumption enabled, the API carries one
     * on from its token only.
     */
    private static function continuesAPausedTurn(stdClass $body): bool
    {
        $messages = is_array($body->messages ?? null) ? $body->messages : [];
        $message = end($messages);
        $content = $message instanceof stdClass ? $message->content ?? null : null;
        $last = is_array($content) ? end($content) : null;
        $type = $last instanceof stdClass ? $last->type ?? null : null;

        // the underscore in front leaves out your own tools' `tool_use` and `tool_result`
        return $messages === [] || (is_string($type) && (str_ends_with($type, '_tool_use') || str_ends_with($type, '_tool_result')));
    }

    /**
     * The request's JSON object, its own objects kept as objects; null when it has none.
     */
    private static function body(RequestInterface $request): ?stdClass
    {
        $stream = $request->getBody();

        if (! $stream->isSeekable()) {
            return null;
        }

        $stream->rewind();
        $body = json_decode($stream->getContents());
        $stream->rewind();

        return $body instanceof stdClass ? $body : null;
    }

    private static function withBody(RequestInterface $request, stdClass $body): RequestInterface
    {
        return $request->withBody((new Psr17Factory)->createStream(self::encode($body)))->withoutHeader('Content-Length');
    }

    /**
     * Adds the beta to the request's `anthropic-beta`, once. A request that doesn't enable resumption gets it too, since
     * its history can hold a turn that did.
     */
    private static function withBeta(RequestInterface $request): RequestInterface
    {
        return $request->withHeader('anthropic-beta', implode(',', array_unique([...self::betas($request), self::BETA])));
    }

    /**
     * @return list<string>
     */
    private static function betas(RequestInterface $request): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $request->getHeaderLine('anthropic-beta'))), fn (string $beta): bool => $beta !== ''));
    }

    /**
     * A float stays one (`1.0`, never `1`): the API refuses a resuming request that changed.
     */
    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
