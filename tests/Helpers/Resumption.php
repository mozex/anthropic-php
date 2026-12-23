<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Factory;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Threads\MessageThread;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The Resumable Messages page's paused response, and the response and events the "responses and streams" page shows, as
 * JSON and SSE text.
 *
 * @return array<string, string>
 */
function resumptionDocsExamples(): array
{
    return [
        'paused response' => <<<'JSON'
        {
          "id": "msg_01XFDUDYJgAACzvnptvVoYEL",
          "type": "message",
          "role": "assistant",
          "content": [{ "type": "thinking", "thinking": "", "signature": "EqQBCgIYAhIM" }],
          "incomplete_content": [{ "type": "incomplete_text", "text": "An ind", "citations": null }],
          "stop_reason": "max_tokens",
          "stop_details": {
            "type": "max_tokens",
            "resumption": { "type": "available", "token": "Er0BCkYIBxgC" }
          }
        }
        JSON,
        'stop_details of a refusal' => <<<'JSON'
        {
          "type": "refusal",
          "category": "cyber",
          "explanation": "This request was declined because it could enable cyber harm.",
          "resumption": { "type": "available_on_other_model", "token": "Er0BCkYIBxgC" }
        }
        JSON,
        'paused stream' => <<<'SSE'
        event: content_block_delta
        data: {"type": "content_block_delta", "index": 1, "replayed": false, "delta": {"type": "text_delta", "text": "An ind"}}

        event: content_block_stop
        data: {"type": "content_block_stop", "index": 1, "incomplete": true}

        event: message_delta
        data: {"type": "message_delta", "delta": {"stop_reason": "max_tokens", "stop_sequence": null, "stop_details": {"type": "max_tokens", "resumption": {"type": "available", "token": "Er0BCkYIBxgC"}}}, "usage": {"output_tokens": 32768}}

        event: message_stop
        data: {"type": "message_stop"}


        SSE,
        'stream of the resuming request' => <<<'SSE'
        event: content_block_start
        data: {"type": "content_block_start", "index": 0, "content_block": {"type": "text", "text": ""}}

        event: content_block_delta
        data: {"type": "content_block_delta", "index": 0, "replayed": true, "delta": {"type": "text_delta", "text": "An ind"}}

        event: content_block_delta
        data: {"type": "content_block_delta", "index": 0, "replayed": false, "delta": {"type": "text_delta", "text": "ex speeds up"}}


        SSE,
    ];
}

/**
 * A client that answers each request with the next reply of its script, whole or as a stream, as the request asks.
 */
class ResumableClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<array<string, mixed>|ResponseInterface|Throwable> */
    protected array $script;

    /**
     * @param  array<string, mixed>|ResponseInterface|Throwable  ...$script
     */
    public function __construct(array|ResponseInterface|Throwable ...$script)
    {
        $this->script = array_values($script);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $number = count($this->requests);
        $reply = array_shift($this->script) ?? throw new LogicException("No reply for request {$number}.");

        if ($reply instanceof Throwable) {
            throw $reply;
        }

        if ($reply instanceof ResponseInterface) {
            return $reply;
        }

        $this->answering($number, $reply);

        return ($this->body($number - 1)['stream'] ?? false) === true
            ? new Response(200, ['Content-Type' => 'text/event-stream', 'request-id' => "req_{$number}"], resumableEvents($number, $reply))
            : new Response(200, ['Content-Type' => 'application/json', 'request-id' => "req_{$number}"], json_encode(resumableMessage($number, $reply), JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param  array<string, mixed>  $reply
     */
    protected function answering(int $number, array $reply): void {}

    /**
     * @return array<string, mixed>
     */
    public function body(int $index): array
    {
        return json_decode((string) $this->requests[$index]->getBody(), true);
    }

    public function raw(int $index): string
    {
        return (string) $this->requests[$index]->getBody();
    }

    public function client(?Closure $configure = null): Client
    {
        $factory = Anthropic::factory()
            ->withApiKey('foo')
            ->withHttpClient($this)
            ->withStreamHandler(fn (RequestInterface $request): ResponseInterface => $this->sendRequest($request))
            ->withRetrySleep(function (int $milliseconds): void {});

        return ($configure === null ? $factory->withAutoResume(3) : $configure($factory))->make();
    }

    /**
     * The whole reply to a message, streamed or not, and the events a reader of the stream got.
     *
     * @param  array<string, mixed>  $parameters
     * @param  (Closure(Factory): Factory)|null  $configure
     * @return array{CreateResponse, list<array<string, mixed>>}
     */
    public function ask(bool $streamed, array $parameters = [], ?Closure $configure = null): array
    {
        $parameters += ['model' => 'claude-opus-5-6', 'max_tokens' => 32768, 'messages' => [['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.']]];
        $messages = $this->client($configure)->messages();

        if (! $streamed) {
            return [$messages->create($parameters), []];
        }

        $events = [];
        $stream = $messages->createStreamed($parameters)->onEvent(function (CreateStreamedResponse $event) use (&$events): void {
            $events[] = $event->toArray();
        });

        return [$stream->finalMessage(), $events];
    }
}

/**
 * What the events' deltas of a type add up to: what a page that shows them as they come has shown.
 *
 * @param  list<array<string, mixed>>  $events
 */
function shownBy(array $events, string $field = 'text'): string
{
    return implode('', array_map(fn (array $event): string => $event['type'] === 'content_block_delta' ? (string) ($event['delta'][$field] ?? '') : '', $events));
}

/**
 * A reply that stops with `$stop`: `$cut` is how many characters of the last block's text (or a call's JSON) came before
 * the stop, `$replayed` how many of the first block's an earlier reply had.
 *
 * @param  list<array<string, mixed>>  $blocks
 * @param  array<string, mixed>  $more  fields of the message
 * @return array<string, mixed>
 */
function resumable(string $stop, array $blocks, ?string $token = null, ?int $cut = null, int $replayed = 0, array $more = []): array
{
    $details = ['type' => $stop];

    if (in_array($stop, ['max_tokens', 'server_timeout', 'pause_turn'], true)) {
        $details['resumption'] = $token === null ? ['type' => 'unavailable'] : ['type' => 'available', 'token' => $token];
    }

    return ['stop' => $stop, 'details' => $details, 'blocks' => $blocks, 'cut' => $cut, 'replayed' => $replayed, 'more' => $more];
}

/**
 * What a block's deltas carry: the field, the delta's type and the text.
 *
 * @param  array<string, mixed>  $block
 * @return array{string, string, string}|null
 */
function resumableDelta(array $block): ?array
{
    return match ($block['type']) {
        'text' => ['text', 'text_delta', $block['text']],
        'thinking' => ['thinking', 'thinking_delta', $block['thinking']],
        'tool_use', 'server_tool_use', 'mcp_tool_use' => ['partial_json', 'input_json_delta', json_encode($block['input'], JSON_PRESERVE_ZERO_FRACTION)],
        default => null,
    };
}

/**
 * @param  array<string, mixed>  $reply
 * @return array<string, mixed>
 */
function resumableMessage(int $number, array $reply): array
{
    $content = $reply['blocks'];
    $incomplete = [];

    if ($reply['cut'] !== null) {
        $block = array_pop($content);
        $delta = resumableDelta($block);

        if ($delta !== null) {
            $incomplete[] = ['type' => 'incomplete_'.$block['type'], $delta[0] => substr($delta[2], 0, $reply['cut'])]
                + (isset($block['id']) ? ['tool_use_id' => $block['id']] : [])
                + array_diff_key($block, ['id' => true, 'input' => true, 'signature' => true]);
        }
    }

    return [
        'id' => "msg_{$number}",
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-6',
        'content' => $content,
        'incomplete_content' => $incomplete,
        'stop_reason' => $reply['stop'],
        'stop_sequence' => null,
        'stop_details' => $reply['details'],
        'usage' => ['input_tokens' => 10 * $number, 'output_tokens' => 5, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0, 'service_tier' => 'standard'],
        ...$reply['more'],
    ];
}

/**
 * @param  array<string, mixed>  $reply
 */
function resumableEvents(int $number, array $reply): string
{
    $message = resumableMessage($number, $reply);
    $events = [['type' => 'message_start', 'message' => [
        ...array_diff_key($message, ['container' => true]),
        'content' => [],
        'incomplete_content' => [],
        'stop_reason' => null,
        'stop_details' => null,
        'usage' => [...$message['usage'], 'output_tokens' => 1],
    ]]];
    $last = array_key_last($reply['blocks']);

    foreach ($reply['blocks'] as $index => $block) {
        $delta = resumableDelta($block);
        $cut = $index === $last ? $reply['cut'] : null;
        $start = match (true) {
            $delta === null => $block,
            $delta[0] === 'partial_json' => [...$block, 'input' => new ArrayObject],
            default => [...$block, $delta[0] => '', ...(isset($block['signature']) ? ['signature' => ''] : [])],
        };
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => $start];

        if ($delta !== null) {
            $text = substr($delta[2], 0, $cut);
            $replayed = $index === 0 ? min($reply['replayed'], strlen($text)) : 0;

            foreach ([[true, substr($text, 0, $replayed)], [false, substr($text, $replayed)]] as [$isReplayed, $part]) {
                foreach ($part === '' ? [] : str_split($part, 4) as $piece) {
                    $events[] = ['type' => 'content_block_delta', 'index' => $index, 'replayed' => $isReplayed, 'delta' => ['type' => $delta[1], $delta[0] => $piece]];
                }
            }

            if (isset($block['signature']) && $cut === null) {
                $events[] = ['type' => 'content_block_delta', 'index' => $index, 'replayed' => false, 'delta' => ['type' => 'signature_delta', 'signature' => $block['signature']]];
            }
        }

        $events[] = ['type' => 'content_block_stop', 'index' => $index, 'incomplete' => $cut !== null];
    }

    $events[] = ['type' => 'message_delta', 'delta' => [
        'stop_reason' => $message['stop_reason'], 'stop_sequence' => null, 'stop_details' => $message['stop_details'],
        ...array_intersect_key($message, ['container' => true]),
    ], 'usage' => $message['usage']];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
}

const RESUMED_ASK = ['role' => 'user', 'content' => 'Write a 30,000-word guide to SQL indexes.'];
const RESUMED_THINKING = ['type' => 'thinking', 'thinking' => 'Plan it.', 'signature' => 'EqQBCgIYAhIM'];
const RESUMED_TEXT = ['type' => 'text', 'text' => 'An index speeds up reads.'];

/**
 * A thread over a client that answers with this script and doesn't resume by itself, resumption enabled.
 *
 * @param  array<string, mixed>  $parameters
 */
function pausableThread(ResumableClient $http, array $parameters = [], ?Closure $configure = null, bool $continueUnthreaded = false): MessageThread
{
    return $http->client($configure ?? fn (Factory $factory): Factory => $factory)->messages()->thread(resumableFields(['resumption' => ['type' => 'enabled'], ...$parameters]), $continueUnthreaded);
}

/**
 * A thread over a client that resumes turns by itself.
 *
 * @param  array<string, mixed>  $parameters
 */
function resumingThread(ResumableClient $http, array $parameters = [], int $maxResumes = 3, bool $continueUnthreaded = false): MessageThread
{
    return $http->client(fn (Factory $factory): Factory => $factory->withAutoResume($maxResumes))->messages()->thread(resumableFields($parameters), $continueUnthreaded);
}

/**
 * @param  array<string, mixed>  $parameters
 * @return array<string, mixed>
 */
function resumableFields(array $parameters): array
{
    return [
        'model' => 'claude-opus-5-6', 'max_tokens' => 32768, 'system' => 'You write guides.',
        'tools' => [['name' => 'publish', 'input_schema' => ['type' => 'object', 'properties' => new ArrayObject]]],
        ...$parameters,
    ];
}

/**
 * A turn, streamed or not, its reply whole.
 *
 * @param  array<string, mixed>|null  $message
 * @param  array<string, mixed>  $parameters
 */
function threadTurn(MessageThread $thread, bool $streamed, ?array $message = RESUMED_ASK, array $parameters = []): CreateResponse
{
    return $streamed ? $thread->sendStream($message, $parameters)->finalMessage() : $thread->send($message, $parameters);
}

/**
 * The docs' paused reply: a complete thinking block, the text cut after "An ind".
 *
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function pausedGuide(string $token = 'token-1', string $stop = 'max_tokens', array $more = []): array
{
    return resumable($stop, [RESUMED_THINKING, RESUMED_TEXT], $token, cut: 6, more: $more);
}

/**
 * The reply that goes on with it.
 *
 * @return array<string, mixed>
 */
function restOfGuide(): array
{
    return resumable('end_turn', [RESUMED_TEXT], replayed: 6);
}

function threadLost(string $code = 'thread_not_found', int $status = 404): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => [
        'type' => $status === 404 ? 'not_found_error' : 'invalid_request_error', 'message' => 'No thread.', 'details' => ['error_code' => $code],
    ]]));
}

function overloaded(): Response
{
    return new Response(529, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}');
}
