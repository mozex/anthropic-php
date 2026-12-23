<?php

declare(strict_types=1);

namespace Anthropic\Resumption;

use Anthropic\Exceptions\ErrorException;
use Anthropic\Middleware\SplicedStream;
use Anthropic\Responses\Messages\CreateResponseIncompleteContent;
use Closure;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use Throwable;

/**
 * The stream of a turn that `AutoResume` finishes: the first response's events as they come, and when it stops with a
 * token, the next one's behind them, so the reader gets one message. Each resuming request goes out while the stream is
 * read.
 *
 * - The first response's `message_start` stands for the turn; the later ones' aren't sent. Their blocks' indices count on.
 * - The stop of a block that was cut waits: the next response sends that block again from its start, and only what the
 *   reader hasn't had goes on, in the same block. When no response carries it on, its stop goes out as it came.
 * - A block whose content comes in its start, not in deltas, waits for its stop, and one that was cut isn't sent.
 * - The end is the last response's, with the usage of them all. When a response ends and another follows, and when that
 *   one starts, a `message_delta` without a stop reason has the usage so far, so a stream that fails or is dropped later
 *   has reported what was billed.
 * - A turn of one response passes through byte for byte.
 *
 * @internal
 */
class ResumedStream extends SplicedStream
{
    /**
     * The blocks that fill in deltas, so a cut one can be carried on.
     */
    private const FILLED = ['text', 'thinking', 'connector_text', 'tool_use', 'server_tool_use', 'mcp_tool_use', 'compaction'];

    /**
     * The current response as its `message_start` and `message_delta` have it.
     */
    private ?stdClass $message = null;

    /**
     * Its last events, kept until it's known whether another response follows.
     *
     * @var list<array{0: string, 1: string}>
     */
    private array $ending = [];

    /**
     * Where its index 0 lands.
     */
    private int $offset = 0;

    /**
     * The stop of the block that was cut, not sent yet, its type, and whether a response before this one cut it.
     *
     * @var array{data: string, type: mixed, carried: bool}|null
     */
    private ?array $held = null;

    /**
     * The block the current response stopped inside, for its `incomplete_content`: the block and a call's JSON so far.
     *
     * @var array{stdClass, string}|null
     */
    private ?array $cut = null;

    /**
     * The start of a block that doesn't fill in deltas, not sent yet.
     */
    private ?string $waiting = null;

    /**
     * Whether the next read asks for the next response.
     */
    private bool $resuming = false;

    /**
     * What the check threw, which ends the stream.
     */
    private ?Throwable $failure = null;

    /**
     * A failed read's exception, thrown once the reader has what came before it; the stream can be read on after it.
     */
    private ?Throwable $unread = null;

    /**
     * @param  Closure(): bool  $wants  whether to resume the turn from where it stopped
     * @param  Closure(): ResponseInterface  $resume  sends the resuming request, and throws its error
     */
    public function __construct(
        private ResponseInterface $response,
        private readonly Turn $turn,
        private readonly Closure $wants,
        private readonly Closure $resume,
    ) {
        $this->body = $response->getBody();
    }

    protected function advance(): void
    {
        if ($this->unread !== null) {
            [$exception, $this->unread] = [$this->unread, null];

            throw $exception;
        }

        if ($this->failure !== null || $this->resuming) {
            $this->next();

            return;
        }

        try {
            $event = $this->nextEvent();
        } catch (Throwable $exception) {
            if ($this->ending === []) {
                throw $exception;
            }

            $this->sendEnding();
            $this->unread = $exception;

            return;
        }

        if ($event === null) {
            $this->flush();

            return;
        }

        [$type, $data] = $event;

        match ($type) {
            'message_start' => $this->started($data),
            'content_block_start' => $this->opened($data),
            'content_block_delta' => $this->filled($data),
            'content_block_stop' => $this->closed($data),
            'message_delta' => $this->ending($data),
            'message_stop' => $this->finished($data),
            'error' => $this->failed($data),
            default => $this->emit($type, $data),
        };
    }

    private function started(string $data): void
    {
        $message = self::decode($data)->message ?? null;
        $this->message = $message instanceof stdClass ? $message : new stdClass;
        $this->offset = $this->turn->blocks();

        // a call that code execution made can come whole in the start, with its stop
        $blocks = array_values(array_filter(is_array($this->message->content ?? null) ? $this->message->content : [], fn (mixed $block): bool => $block instanceof stdClass));
        $this->blocks = $blocks;

        if (! $this->turn->isResumed()) {
            $this->emit('message_start', $data);

            return;
        }

        $this->report($this->message);

        if ($blocks !== []) {
            $this->release();
        }

        foreach ($blocks as $index => $block) {
            $this->emit('content_block_start', self::encode((object) ['type' => 'content_block_start', 'index' => $this->offset + $index, 'content_block' => $block]));
            $this->emit('content_block_stop', self::encode((object) ['type' => 'content_block_stop', 'index' => $this->offset + $index]));
        }

        if (isset($this->message->stop_reason)) {
            $this->ending[] = ['message_delta', self::encode((object) ['type' => 'message_delta', 'delta' => (object) [
                'stop_reason' => $this->message->stop_reason,
                'stop_sequence' => $this->message->stop_sequence ?? null,
                'stop_details' => $this->message->stop_details ?? null,
            ]])];
        }
    }

    private function opened(string $data): void
    {
        $event = self::decode($data);
        $index = $event->index ?? null;
        $block = $event->content_block ?? null;

        if (! is_int($index) || ! $block instanceof stdClass) {
            $this->emit('content_block_start', $data);

            return;
        }

        $this->blocks[$index] = clone $block;
        $this->cut = null;
        $type = $block->type ?? null;
        $fills = in_array($type, self::FILLED, true);

        if ($this->held !== null) {
            // the cut block again, from its start: the reader has it open already
            if ($this->held['carried'] && $fills && $this->held['type'] === $type) {
                return;
            }

            $this->release();
        }

        if ($fills) {
            $this->emit('content_block_start', $this->shifted($data));
        } else {
            $this->waiting = $this->shifted($data);
        }
    }

    private function filled(string $data): void
    {
        $event = self::decode($data);
        $index = $event->index ?? null;
        $delta = $event->delta ?? null;

        if (is_int($index) && isset($this->blocks[$index]) && $delta instanceof stdClass) {
            $this->fold($index, $delta);
        }

        // what the reader had of the cut block
        if ($this->held !== null && ($event->replayed ?? null) === true) {
            return;
        }

        $this->startWaiting();
        $this->emit('content_block_delta', $this->shifted($data));
    }

    private function closed(string $data): void
    {
        $event = self::decode($data);
        $index = $event->index ?? null;

        if (($event->incomplete ?? null) === true) {
            $type = is_int($index) ? $this->blocks[$index]->type ?? null : null;

            if (is_int($index) && isset($this->blocks[$index])) {
                $this->cut = [$this->blocks[$index], $this->inputs[$index] ?? ''];
                unset($this->blocks[$index], $this->inputs[$index]);
            }

            if ($this->waiting === null) {
                $this->held = ['data' => $this->shifted($data), 'type' => $type, 'carried' => false];
            }

            $this->waiting = null;

            return;
        }

        $this->startWaiting();
        $this->held = null;
        $this->emit('content_block_stop', $this->shifted($data));
    }

    private function ending(string $data): void
    {
        $this->ending[] = ['message_delta', $data];
        $event = self::decode($data);

        if ($event === null || $this->message === null) {
            return;
        }

        foreach (get_object_vars($event) as $key => $value) {
            if (! in_array($key, ['type', 'delta', 'usage'], true) && $value !== null) {
                $this->message->{$key} = $value;
            }
        }

        // the stop is final, null included
        $delta = $event->delta ?? null;

        foreach ($delta instanceof stdClass ? get_object_vars($delta) : [] as $key => $value) {
            if ($value !== null || str_starts_with($key, 'stop_')) {
                $this->message->{$key} = $value;
            }
        }

        // its counts are cumulative
        if (($event->usage ?? null) instanceof stdClass) {
            $this->message->usage = (object) [
                ...(($this->message->usage ?? null) instanceof stdClass ? get_object_vars($this->message->usage) : []),
                ...array_filter(get_object_vars($event->usage), fn (mixed $value): bool => $value !== null),
            ];
        }
    }

    /**
     * The response is whole: the turn goes on in another, or ends here.
     */
    private function finished(string $data): void
    {
        $this->ending[] = ['message_stop', $data];

        if ($this->message === null) {
            $this->flush();

            return;
        }

        $this->message->content = $this->folded();

        if ($this->cut !== null) {
            [$block, $json] = $this->cut;
            $this->message->incomplete_content = CreateResponseIncompleteContent::ofCut((array) json_decode(self::encode($block), true), $json);
        }

        $this->turn->join($this->message, $this->response);
        $this->message = $this->cut = null;

        try {
            $this->resuming = ($this->wants)();
        } catch (Throwable $exception) {
            $this->failure = $exception;
        }

        if ($this->resuming || $this->failure !== null) {
            $this->report();
        } else {
            $this->flush();
        }
    }

    /**
     * Goes on with the next response, or throws what stopped the turn from going on: the stream has ended then.
     */
    private function next(): void
    {
        $this->done = true;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->response = ($this->resume)();
        $this->readFrom($this->response->getBody());

        $this->done = $this->resuming = false;
        $this->ending = [];

        if ($this->held !== null) {
            $this->held['carried'] = true;
        }
    }

    /**
     * Ends the stream: the stop of a block no response carried on, and the last response's end. One that ended before its
     * `message_stop` gives what it had.
     */
    private function flush(): void
    {
        $this->done = true;

        if ($this->held !== null && ($this->message === null || ! $this->held['carried'])) {
            $this->release();
        }

        $this->sendEnding();
    }

    /**
     * An `error` event in place of the response's end, after what was held back of that. It names the request that failed,
     * which the headers the reader has, the first response's, don't.
     */
    private function failed(string $data): void
    {
        $this->sendEnding();
        $event = $this->turn->isResumed() ? self::decode($data) : null;
        $requestId = ErrorException::requestIdOf($this->response);

        if ($event !== null && $requestId !== null && ! isset($event->request_id)) {
            $event->request_id = $requestId;
            $data = self::encode($event);
        }

        $this->emit('error', $data);
    }

    /**
     * The events kept back, a resumed turn's `message_delta` with the usage of every request and the latest container.
     */
    private function sendEnding(): void
    {
        foreach ($this->ending as [$type, $data]) {
            $event = $type === 'message_delta' && $this->turn->isResumed() ? self::decode($data) : null;

            if ($event !== null) {
                $event->usage = $this->turn->usage($this->message);

                if ($this->turn->container() !== null && ($event->delta ?? null) instanceof stdClass) {
                    $event->delta->container = $this->turn->container();
                }

                $data = self::encode($event);
            }

            $this->emit($type, $data);
        }

        $this->ending = [];
    }

    /**
     * The usage so far, in a `message_delta` that stops nothing.
     */
    private function report(?stdClass $started = null): void
    {
        $this->emit('message_delta', self::encode((object) [
            'type' => 'message_delta',
            'delta' => (object) ['stop_reason' => null, 'stop_sequence' => null],
            'usage' => $this->turn->usage($started),
        ]));
    }

    /**
     * Sends the stop of the cut block, which no response carries on.
     */
    private function release(): void
    {
        if ($this->held !== null) {
            $this->emit('content_block_stop', $this->held['data']);
            $this->held = null;
        }
    }

    private function startWaiting(): void
    {
        if ($this->waiting !== null) {
            $this->emit('content_block_start', $this->waiting);
            $this->waiting = null;
        }
    }

    /**
     * An event with its block's index in the turn.
     */
    private function shifted(string $data): string
    {
        $event = $this->offset === 0 ? null : self::decode($data);

        if ($event === null || ! is_int($event->index ?? null)) {
            return $data;
        }

        $event->index += $this->offset;

        return self::encode($event);
    }

    /**
     * The response's complete blocks, each call with its input.
     *
     * @return list<stdClass>
     */
    private function folded(): array
    {
        ksort($this->blocks);

        foreach ($this->inputs as $index => $json) {
            $input = json_decode($json);

            if ($input !== null && isset($this->blocks[$index])) {
                $this->blocks[$index]->input = $input;
            }
        }

        return array_values($this->blocks);
    }
}
