<?php

declare(strict_types=1);

namespace Anthropic\Resumption;

use Anthropic\Schema\EmptyObjects;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * One assistant turn over the responses that make it: their blocks, their usage, and the token the last one gave. Every
 * JSON object is a `stdClass`, so an empty one goes back to the API as `{}`: a changed block is refused.
 *
 * @internal
 */
class Turn
{
    /**
     * The turn so far, as one response of the API's would hold it; null before the first one.
     */
    public ?stdClass $message = null;

    /**
     * The last response, for its headers.
     */
    public ?ResponseInterface $response = null;

    /**
     * The complete blocks of every response, in order.
     *
     * @var list<mixed>
     */
    private array $content = [];

    /**
     * The latest code execution container, which a resuming request names.
     */
    private ?stdClass $container = null;

    /**
     * The usage of each model's responses, summed: models have prices of their own, so theirs are never added up.
     *
     * @var array<string, array<array-key, mixed>>
     */
    private array $usage = [];

    /**
     * Every response's `usage.iterations` entries, one made for a response that lists none.
     *
     * @var list<stdClass>
     */
    private array $iterations = [];

    /**
     * How many times the turn was resumed after each stop reason.
     *
     * @var array<string, int>
     */
    private array $resumes = [];

    /**
     * Adds a response: what it stopped with is the turn's stop, its blocks follow the others.
     */
    public function join(stdClass $message, ResponseInterface $response): void
    {
        $this->content = [...$this->content, ...array_values(is_array($message->content ?? null) ? $message->content : [])];
        $this->container = ($message->container ?? null) instanceof stdClass ? $message->container : $this->container;
        [$this->usage, $this->iterations] = $this->added($message);
        $this->response = $response;

        $this->message = clone $message;
        $this->message->content = $this->content;
        $this->message->usage = $this->usageOf(self::model($message), $this->usage, $this->iterations);

        if ($this->container !== null) {
            $this->message->container = $this->container;
        }
    }

    /**
     * How many complete blocks the turn has: where the next response's first block goes.
     */
    public function blocks(): int
    {
        return count($this->content);
    }

    public function container(): ?stdClass
    {
        return $this->container;
    }

    /**
     * The last response's ID, which a thread goes on from; a resumed stream's `message_start` has the first one's.
     */
    public function id(): ?string
    {
        $id = $this->message->id ?? null;

        return is_string($id) ? $id : null;
    }

    /**
     * The complete blocks so far as a request's `messages` takes them, every empty object kept.
     *
     * @return list<mixed>
     */
    public function content(): array
    {
        $content = EmptyObjects::decode(json_encode($this->content, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        return is_array($content) ? array_values($content) : [];
    }

    /**
     * Whether a fallback model wrote any of it, which a thread doesn't keep.
     */
    public function isFromAFallbackModel(): bool
    {
        return array_filter($this->iterations, fn (stdClass $iteration): bool => ($iteration->type ?? null) === 'fallback_message') !== [];
    }

    /**
     * The usage so far, with what a response that has only started reports added.
     */
    public function usage(?stdClass $started = null): stdClass
    {
        [$usage, $iterations] = $started === null ? [$this->usage, $this->iterations] : $this->added($started);

        return $this->usageOf(self::model($started ?? $this->message ?? new stdClass), $usage, $iterations);
    }

    /**
     * The token that resumes the turn, null when it's over or can't be resumed.
     */
    public function token(): ?string
    {
        $details = $this->message->stop_details ?? null;
        $resumption = $details instanceof stdClass ? $details->resumption ?? null : null;

        return $resumption instanceof stdClass && ($resumption->type ?? null) === 'available' && is_string($resumption->token ?? null) ? $resumption->token : null;
    }

    /**
     * @return array<string, int>
     */
    public function resumes(): array
    {
        return $this->resumes;
    }

    public function isResumed(): bool
    {
        return $this->resumes !== [];
    }

    /**
     * Counts a resume after the stop the turn is at.
     */
    public function resumed(): void
    {
        $reason = $this->message->stop_reason ?? null;
        $reason = is_string($reason) ? $reason : '';
        $this->resumes[$reason] = ($this->resumes[$reason] ?? 0) + 1;
    }

    /**
     * The turn's first request as its next one: the complete blocks on one assistant message at the end, the container
     * and the token. The token goes last, since Google's own Vertex AI can miss the prompt cache when it comes before
     * the messages.
     */
    public function continued(stdClass $body): stdClass
    {
        if ($this->content !== []) {
            $messages = is_array($body->messages ?? null) ? $body->messages : [];
            $last = end($messages);

            // the start of a turn the caller sent, whose blocks these follow
            if ($last instanceof stdClass && ($last->role ?? null) === 'assistant') {
                array_pop($messages);
                $given = $last->content ?? [];
                $given = is_string($given) ? ($given === '' ? [] : [(object) ['type' => 'text', 'text' => $given]]) : $given;
            } else {
                $last = (object) ['role' => 'assistant'];
                $given = [];
            }

            $last->content = [...(is_array($given) ? array_values($given) : []), ...$this->content];
            $body->messages = [...$messages, $last];
        }

        if ($this->container !== null) {
            $id = $this->container->id ?? null;
            // a container given with its skills keeps them
            $body->container = ($body->container ?? null) instanceof stdClass ? (object) ['id' => $id, ...array_diff_key((array) $body->container, ['id' => true])] : $id;
        }

        unset($body->resumption);
        $body->resumption = (object) ['type' => 'enabled', 'token' => $this->token()];

        return $body;
    }

    /**
     * The usage by model and the iterations with a response's added.
     *
     * @return array{array<string, array<array-key, mixed>>, list<stdClass>}
     */
    private function added(stdClass $message): array
    {
        $model = self::model($message);
        $usage = ($message->usage ?? null) instanceof stdClass ? get_object_vars($message->usage) : [];
        $entries = array_values(array_filter(is_array($usage['iterations'] ?? null) ? $usage['iterations'] : [], fn (mixed $entry): bool => $entry instanceof stdClass));
        unset($usage['iterations']);

        if ($entries === []) {
            $entries[] = (object) array_filter([
                'type' => 'message',
                'input_tokens' => $usage['input_tokens'] ?? 0,
                'output_tokens' => $usage['output_tokens'] ?? 0,
                'cache_read_input_tokens' => $usage['cache_read_input_tokens'] ?? 0,
                'cache_creation_input_tokens' => $usage['cache_creation_input_tokens'] ?? 0,
                'cache_creation' => $usage['cache_creation'] ?? null,
            ], fn (mixed $value): bool => $value !== null);
        }

        // each attempt names its model, so one that names none served the same as the attempt after it
        $named = [];
        $served = $model;

        foreach (array_reverse($entries) as $entry) {
            $entry = clone $entry;

            if (in_array($entry->type ?? null, ['message', 'fallback_message'], true)) {
                $entry->model ??= $served;
                $served = is_string($entry->model) ? $entry->model : $served;
            }

            array_unshift($named, $entry);
        }

        return [[...$this->usage, $model => self::sum($this->usage[$model] ?? [], $usage)], [...$this->iterations, ...$named]];
    }

    /**
     * @param  array<string, array<array-key, mixed>>  $usage
     * @param  list<stdClass>  $iterations
     */
    private function usageOf(string $model, array $usage, array $iterations): stdClass
    {
        return (object) [...($usage[$model] ?? []), 'iterations' => $iterations];
    }

    /**
     * Counts added up, at any depth; anything else, such as the service tier, is the later one's, unless it's null.
     *
     * @param  array<array-key, mixed>  $total
     * @param  array<array-key, mixed>  $usage
     * @return array<array-key, mixed>
     */
    private static function sum(array $total, array $usage): array
    {
        foreach ($usage as $key => $value) {
            $before = $total[$key] ?? null;

            $total[$key] = match (true) {
                $value instanceof stdClass => (object) self::sum($before instanceof stdClass ? get_object_vars($before) : [], get_object_vars($value)),
                (is_int($value) || is_float($value)) && (is_int($before) || is_float($before)) => $before + $value,
                default => $value ?? $before,
            };
        }

        return $total;
    }

    /**
     * The model that answered, after a server-side fallback the one its last block hands to.
     */
    private static function model(stdClass $message): string
    {
        $model = is_string($message->model ?? null) ? $message->model : '';

        foreach (is_array($message->content ?? null) ? $message->content : [] as $block) {
            $to = $block instanceof stdClass && ($block->type ?? null) === 'fallback' ? $block->to ?? null : null;
            $model = $to instanceof stdClass && is_string($to->model ?? null) ? $to->model : $model;
        }

        return $model;
    }
}
