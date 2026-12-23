<?php

declare(strict_types=1);

namespace Anthropic\ValueObjects\Transporter;

use Anthropic\Exceptions\TimeoutException;
use Anthropic\Exceptions\TransporterException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A download's body, read as it arrives, that fails when it's cut off: PHP's HTTP streams report a connection closed
 * partway as the end of the file, so a caller would keep a part of the file as if it were all of it. The bytes are
 * counted against `Content-Length`, when the answer has one that counts what is read.
 *
 * @internal
 */
class DownloadStream implements StreamInterface
{
    private int $position = 0;

    private function __construct(private readonly StreamInterface $body, private readonly ?int $length) {}

    public static function fromResponse(ResponseInterface $response): self
    {
        $length = trim($response->getHeaderLine('Content-Length'));

        // a body the HTTP client decodes, or one sent in chunks, holds another number of bytes than the header says
        $counted = ctype_digit($length) && $response->getHeaderLine('Transfer-Encoding') === ''
            && in_array(strtolower(trim($response->getHeaderLine('Content-Encoding'))), ['', 'identity'], true);

        return new self($response->getBody(), $counted ? (int) $length : null);
    }

    /**
     * @throws TransporterException when the body ended before its whole length, a TimeoutException when it went silent
     */
    public function read(int $length): string
    {
        try {
            $bytes = $this->body->read($length);
        } catch (RuntimeException $exception) {
            throw match (true) {
                $this->body->getMetadata('timed_out') === true => new TimeoutException(new class('The download timed out: nothing arrived for the HTTP client\'s timeout.', 0, $exception) extends RuntimeException implements ClientExceptionInterface {}),
                // Guzzle 8 counts the bytes itself, those of an answer sent in chunks too
                str_starts_with($exception->getMessage(), 'Response body ended before') => $this->cutOff(),
                default => $exception,
            };
        }

        $this->position += strlen($bytes);

        if ($this->body->eof() && $this->isShort()) {
            throw $this->cutOff();
        }

        return $bytes;
    }

    /**
     * Whether everything was read; a body that ended early hasn't, so the next read says so.
     */
    public function eof(): bool
    {
        return $this->body->eof() && ! $this->isShort();
    }

    public function getContents(): string
    {
        $contents = '';

        while (! $this->eof()) {
            $contents .= $this->read(1_048_576);
        }

        return $contents;
    }

    public function __toString(): string
    {
        if ($this->isSeekable()) {
            $this->rewind();
        }

        return $this->getContents();
    }

    public function close(): void
    {
        $this->body->close();
    }

    /**
     * The body's own resource, whose reads nothing checks.
     */
    public function detach(): mixed
    {
        return $this->body->detach();
    }

    public function getSize(): ?int
    {
        return $this->length ?? $this->body->getSize();
    }

    public function tell(): int
    {
        return $this->body->tell();
    }

    public function isSeekable(): bool
    {
        return $this->body->isSeekable();
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->body->seek($offset, $whence);
        $this->position = $this->body->tell();
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('A download is read-only.');
    }

    public function isReadable(): bool
    {
        return $this->body->isReadable();
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $this->body->getMetadata($key);
    }

    private function cutOff(): TransporterException
    {
        $arrived = $this->length === null ? $this->position : "{$this->position} of {$this->length}";

        return new TransporterException(new class("The download was cut off: {$arrived} bytes arrived.") extends RuntimeException implements ClientExceptionInterface {});
    }

    private function isShort(): bool
    {
        return $this->length !== null && $this->position < $this->length;
    }
}
