<?php

declare(strict_types=1);

namespace Anthropic\Middleware;

use Anthropic\Responses\Concerns\ReadsReadyBytes;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The body of an answer made of more than one streamed response, for a middleware that asks for the next one while the
 * reader reads: a stream to pull from, which gives what one event made as soon as it's there. A subclass takes the
 * responses' events one at a time in `advance()` and emits what the reader gets.
 *
 * An event is its name and its data as they came, so one that doesn't change passes through byte for byte; one that does
 * is decoded with its objects kept, so an empty `{}` goes out as `{}`. The blocks fold the same way, for a request that
 * sends them back.
 *
 * @internal
 */
abstract class SplicedStream implements StreamInterface
{
    use ReadsReadyBytes;

    /**
     * The current response's body.
     */
    protected StreamInterface $body;

    protected bool $done = false;

    /**
     * The current response's blocks as they fold, by its own index.
     *
     * @var array<int, stdClass>
     */
    protected array $blocks = [];

    /**
     * Its tool inputs' JSON so far, by its own index.
     *
     * @var array<int, string>
     */
    protected array $inputs = [];

    /**
     * The spliced bytes not yet read.
     */
    private string $out = '';

    /**
     * The current response's bytes not yet parsed.
     */
    private string $raw = '';

    private bool $upstreamEnded = false;

    private int $position = 0;

    /**
     * Takes the current response's next event, and emits what the reader gets for it.
     */
    abstract protected function advance(): void;

    public function read(int $length): string
    {
        while ($this->out === '' && ! $this->done) {
            $this->advance();
        }

        $chunk = substr($this->out, 0, $length);
        $this->out = substr($this->out, strlen($chunk));
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function eof(): bool
    {
        return $this->done && $this->out === '';
    }

    public function getContents(): string
    {
        $contents = '';

        while (! $this->eof()) {
            $contents .= $this->read(65536);
        }

        return $contents;
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        $this->done = true;
        $this->out = '';
        $this->body->close();
    }

    public function detach(): null
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('A spliced stream is not seekable.');
    }

    public function rewind(): void
    {
        throw new RuntimeException('A spliced stream is not seekable.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('A spliced stream is not writable.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }

    /**
     * Reads the next response from here on, in place of the current one.
     */
    protected function readFrom(StreamInterface $body): void
    {
        $this->body->close();
        $this->body = $body;
        $this->raw = '';
        $this->upstreamEnded = false;
        $this->blocks = $this->inputs = [];
    }

    /**
     * Folds a delta into its block: in place, so a long answer costs no more than its length.
     */
    protected function fold(int $index, stdClass $delta): void
    {
        $block = $this->blocks[$index];

        if (($delta->type ?? null) === 'input_json_delta') {
            $this->inputs[$index] ??= '';
            $this->inputs[$index] .= is_string($delta->partial_json ?? null) ? $delta->partial_json : '';

            return;
        }

        match ($delta->type ?? null) {
            'text_delta' => self::append($block, 'text', $delta->text ?? null),
            'thinking_delta' => self::append($block, 'thinking', $delta->thinking ?? null),
            'signature_delta' => self::append($block, 'signature', $delta->signature ?? null),
            'citations_delta' => $block->citations = [...(is_array($block->citations ?? null) ? $block->citations : []), $delta->citation ?? null],
            'compaction_delta' => self::compact($block, $delta),
            default => null,
        };
    }

    /**
     * The current response's next event: its name and its data, the `data:` lines joined; null at its end.
     *
     * @return array{0: string, 1: string}|null
     */
    protected function nextEvent(): ?array
    {
        $name = '';
        $data = [];

        while (($line = $this->line()) !== null) {
            if ($line === '') {
                if ($data === [] && $name === '') {
                    continue;
                }

                return self::event($name, $data);
            }

            if (str_starts_with($line, 'event:')) {
                $name = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $value = substr($line, 5);
                $data[] = str_starts_with($value, ' ') ? substr($value, 1) : $value;
            }
        }

        // An event the stream ended in the middle of still counts, as the client's own reader dispatches it.
        return $data === [] ? null : self::event($name, $data);
    }

    /**
     * An event from its name and its `data:` lines, joined; without an `event:` line, it's named by its data's `type`.
     *
     * @param  list<string>  $lines
     * @return array{0: string, 1: string}
     */
    private static function event(string $name, array $lines): array
    {
        $data = implode("\n", $lines);

        if ($name === '') {
            $type = self::decode($data)->type ?? null;
            $name = is_string($type) ? $type : 'message';
        }

        return [$name, $data];
    }

    private function line(): ?string
    {
        while (($position = strpos($this->raw, "\n")) === false) {
            if ($this->upstreamEnded || $this->body->eof()) {
                $this->upstreamEnded = true;

                if ($this->raw === '') {
                    return null;
                }

                $line = $this->raw;
                $this->raw = '';

                return rtrim($line, "\r");
            }

            $ready = self::readReady($this->body);
            $this->upstreamEnded = $ready === null;
            $this->raw .= $ready;
        }

        $line = substr($this->raw, 0, $position);
        $this->raw = substr($this->raw, $position + 1);

        return rtrim($line, "\r");
    }

    protected function emit(string $type, string $data): void
    {
        $this->out .= "event: {$type}\ndata: ".str_replace("\n", "\ndata: ", $data)."\n\n";
    }

    protected static function decode(string $data): ?stdClass
    {
        $decoded = json_decode($data);

        return $decoded instanceof stdClass ? $decoded : null;
    }

    protected static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private static function append(stdClass $block, string $field, mixed $text): void
    {
        if (! is_string($block->{$field} ?? null)) {
            $block->{$field} = '';
        }

        $block->{$field} .= is_string($text) ? $text : '';
    }

    /**
     * Only the keys the delta sends: a replayed compaction block with one more is refused.
     */
    private static function compact(stdClass $block, stdClass $delta): void
    {
        // the summary comes in one delta, whole, or null when there is none
        foreach (['content', 'encrypted_content'] as $key) {
            if (property_exists($delta, $key)) {
                $block->{$key} = $delta->{$key};
            }
        }
    }
}
