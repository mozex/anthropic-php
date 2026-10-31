<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Amazon Bedrock's `InvokeModelWithResponseStream` answer as the Messages API's server-sent events: each `chunk`
 * frame's base64 `bytes` (one Messages event) becomes `event: {type}` and `data: {event}`, an `exception` or `error`
 * frame, or a frame that doesn't decode, an `error` event that ends the stream, as the official SDK turns them. A pull
 * stream: `read()` returns as soon as one event is ready, never waiting to fill the length asked for.
 *
 * @internal
 */
class BedrockStream implements StreamInterface
{
    /**
     * `InvokeModelWithResponseStream`'s exception types, as the Messages API's error types.
     */
    private const ERROR_TYPES = [
        'throttlingException' => 'rate_limit_error',
        'serviceUnavailableException' => 'overloaded_error',
        'modelTimeoutException' => 'timeout_error',
        'validationException' => 'invalid_request_error',
        'internalServerException' => 'api_error',
        'modelStreamErrorException' => 'api_error',
    ];

    private ?EventStream $frames;

    private string $buffer = '';

    /**
     * The bytes read so far.
     */
    private int $position = 0;

    public function __construct(private readonly StreamInterface $body)
    {
        $this->frames = new EventStream($body);
    }

    public function read(int $length): string
    {
        if ($length < 1) {
            return '';
        }

        while ($this->buffer === '' && $this->frames !== null) {
            $this->buffer = $this->nextEvent();
        }

        $read = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($read));
        $this->position += strlen($read);

        return $read;
    }

    public function eof(): bool
    {
        return $this->buffer === '' && $this->frames === null;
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
        $this->frames = null;
        $this->buffer = '';
        $this->body->close();
    }

    /**
     * The events are made here, not read from a resource, so there's none to hand over: the stream closes, as the
     * client's other spliced streams do.
     */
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
        throw new RuntimeException('The stream is not seekable.');
    }

    public function rewind(): void
    {
        throw new RuntimeException('The stream is not seekable.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('The stream is not writable.');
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
     * The next frame as server-sent event text: an event, an error that ends the stream, or nothing for a frame that
     * carries none (the stream's `initial-response`).
     */
    private function nextEvent(): string
    {
        try {
            $frame = $this->frames?->next();
        } catch (RuntimeException $exception) {
            return $this->end('api_error', $exception->getMessage());
        }

        if ($frame === null) {
            $this->frames = null;

            return '';
        }

        $headers = EventStream::headerValues($frame);
        $payload = json_decode($frame['payload'], true);

        return match ($headers[':message-type'] ?? 'event') {
            'exception' => $this->end(
                is_string($headers[':exception-type'] ?? null) ? $headers[':exception-type'] : 'api_error',
                is_array($payload) && is_string($payload['message'] ?? null) ? $payload['message'] : $frame['payload'],
            ),
            'error' => $this->end(
                is_string($headers[':error-code'] ?? null) ? $headers[':error-code'] : 'api_error',
                is_string($headers[':error-message'] ?? null) ? $headers[':error-message'] : $frame['payload'],
            ),
            default => ($headers[':event-type'] ?? null) === 'chunk' ? $this->chunk($payload) : '',
        };
    }

    /**
     * A `chunk` frame's Messages event.
     */
    private function chunk(mixed $payload): string
    {
        $bytes = is_array($payload) && is_string($payload['bytes'] ?? null) ? base64_decode($payload['bytes'], true) : false;
        $event = is_string($bytes) ? json_decode($bytes, true) : null;

        if (! is_string($bytes) || ! is_array($event)) {
            return $this->end('api_error', 'An Amazon Bedrock stream chunk carried no event.');
        }

        $type = is_string($event['type'] ?? null) ? $event['type'] : '';

        // the event as Bedrock sent it, on one line: a line break in JSON can only be whitespace between its tokens
        $data = str_replace(["\r\n", "\r", "\n"], ' ', $bytes);

        return "event: {$type}\ndata: {$data}\n\n";
    }

    /**
     * An `error` event, after which the stream ends: Bedrock's exception types as the Messages API's error types, so
     * the client throws the same exception a first-party stream would (`throttlingException` a `RateLimitException`),
     * the Bedrock type kept in the message.
     */
    private function end(string $type, string $message): string
    {
        $this->frames = null;
        $mapped = self::ERROR_TYPES[$type] ?? null;
        $error = ['type' => $mapped ?? $type, 'message' => $mapped === null ? $message : "{$type}: {$message}"];
        $data = json_encode(['type' => 'error', 'error' => $error], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return "event: error\ndata: {$data}\n\n";
    }
}
