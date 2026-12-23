<?php

declare(strict_types=1);

namespace Anthropic\Resumption;

use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Schema\EmptyObjects;
use Anthropic\ValueObjects\Transporter\Payload;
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
 * A message thread's turn goes on as the thread says (`onThread()`), since the API holds its blocks, or has lost them.
 *
 * @internal
 */
class AutoResume
{
    public const BETA = 'resumption-2026-10-08';

    /**
     * What the thread whose request goes out next has to say about its turn, until `send()` takes it.
     *
     * @var array{goesOn: Closure(Turn, bool): array<string, mixed>, recovers: Closure(ErrorException): bool}|null
     */
    private ?array $thread = null;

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
     * Makes a message thread's request, whose turn then goes on as the thread says. A request with a `thread` that wasn't
     * made in here is left alone.
     *
     * @template T
     *
     * @param  Closure(Turn, bool): array<string, mixed>  $goesOn  the fields of the request that carries the turn on from where it stands (null for one it goes without), or, when the second argument is false, of one that would without the thread
     * @param  Closure(ErrorException): bool  $recovers  whether to ask for those fields again, after the API refused the request
     * @param  Closure(): T  $request
     * @return T
     */
    public function onThread(Closure $goesOn, Closure $recovers, Closure $request): mixed
    {
        $before = $this->thread;
        $this->thread = ['goesOn' => $goesOn, 'recovers' => $recovers];

        try {
            return $request();
        } finally {
            $this->thread = $before;
        }
    }

    /**
     * @param  Closure(RequestInterface): ResponseInterface  $send  one request, with its retries
     * @param  Closure(ResponseInterface): void  $check  throws the error of a resuming request that a stream's reader is waiting on
     */
    public function send(RequestInterface $request, Closure $send, Closure $check): ResponseInterface
    {
        $body = $request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/messages') ? self::body($request) : null;

        $thread = null;

        // taken by the first request made in there, so that nothing the check or a middleware sends meanwhile finds it; a
        // thread that goes on without one needs none of it
        if ($body !== null) {
            [$thread, $this->thread] = [isset($body->thread) ? $this->thread : null, null];
        }

        // Only a thread knows how its turn goes on, where the caller sets `thread` alone. A refusal's credit token comes
        // from a turn without resumption, and the API takes it from one only.
        if ($body === null || (isset($body->thread) && $thread === null) || isset($body->fallback_credit_token)) {
            return $send($request);
        }

        $request = self::withBeta($request);

        if (! property_exists($body, 'resumption') && ! self::continuesAPausedTurn($body)) {
            $body->resumption = (object) ['type' => 'enabled'];
            $request = self::withBody($request, $body);
        }

        $resumption = $body->resumption ?? null;
        $streamed = ($body->stream ?? null) === true;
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
        $wants = fn (): bool => $this->wants($turn, $request, $thread);
        $resume = fn (): ResponseInterface => self::resume($turn, $request, $thread, $send, $check);

        if ($streamed) {
            $stream = new ResumedStream($response, $turn, $wants, function () use ($resume, $check): ResponseInterface {
                $response = $resume();
                $check($response);

                return $response;
            });

            return $response->withBody($stream)->withoutHeader('Content-Length');
        }

        return $this->whole($response, $turn, $wants, $resume);
    }

    /**
     * Sends the request that carries the turn on, a thread's again for as long as the thread recovers from what the API
     * refused it for.
     *
     * @param  array{goesOn: Closure(Turn, bool): array<string, mixed>, recovers: Closure(ErrorException): bool}|null  $thread
     * @param  Closure(RequestInterface): ResponseInterface  $send
     * @param  Closure(ResponseInterface): void  $check
     */
    private static function resume(Turn $turn, RequestInterface $request, ?array $thread, Closure $send, Closure $check): ResponseInterface
    {
        while (true) {
            $response = $send(self::resuming($request, $turn, $thread));

            if ($thread === null) {
                return $response;
            }

            try {
                $check($response);

                return $response;
            } catch (ErrorException $exception) {
                if (! $thread['recovers']($exception)) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * The turn as one response, without a stream.
     *
     * @param  Closure(): bool  $wants
     * @param  Closure(): ResponseInterface  $resume
     */
    private function whole(ResponseInterface $response, Turn $turn, Closure $wants, Closure $resume): ResponseInterface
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

            if (! $wants()) {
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
     *
     * @param  array{goesOn: Closure(Turn, bool): array<string, mixed>, recovers: Closure(ErrorException): bool}|null  $thread
     */
    private function wants(Turn $turn, RequestInterface $request, ?array $thread): bool
    {
        if ($turn->token() === null || ($this->maxResumes !== null && array_sum($turn->resumes()) >= $this->maxResumes)) {
            return false;
        }

        if ($this->shouldResume !== null && ! ($this->shouldResume)($this->paused($turn, $request, $thread))) {
            return false;
        }

        $turn->resumed();

        return true;
    }

    /**
     * @param  array{goesOn: Closure(Turn, bool): array<string, mixed>, recovers: Closure(ErrorException): bool}|null  $thread
     */
    private function paused(Turn $turn, RequestInterface $request, ?array $thread): PausedTurn
    {
        $json = self::encode($turn->message);

        /** @var array<string, mixed> $message */
        $message = json_decode($json, true);
        $message['content'] = EmptyObjects::inputs(is_array($message['content'] ?? null) ? $message['content'] : [], $json, 'content');

        // a thread's as a request without it: the API keeps a thread for an hour, a token for a day
        $resuming = self::resuming($request, $turn, $thread, alone: true);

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
     * The request that carries the turn on. It's made from the first one each time, so only the turn's blocks are held, and
     * its headers, the betas among them, stay.
     *
     * @param  array{goesOn: Closure(Turn, bool): array<string, mixed>, recovers: Closure(ErrorException): bool}|null  $thread
     * @param  bool  $alone  whether a thread's request goes without the thread
     */
    private static function resuming(RequestInterface $request, Turn $turn, ?array $thread, bool $alone = false): RequestInterface
    {
        $body = self::body($request) ?? new stdClass;

        if ($thread === null) {
            return self::withBody($request, $turn->continued($body));
        }

        foreach ($thread['goesOn']($turn, ! $alone) as $field => $value) {
            unset($body->{$field});

            if ($value !== null) {
                // as the client encodes a request: a float stays one in the messages alone
                $body->{$field} = $field === 'messages' ? $value : json_decode(Payload::json([$field => $value]), flags: JSON_THROW_ON_ERROR)->{$field};
            }
        }

        return self::withBody($request, $body);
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
