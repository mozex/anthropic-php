<?php

declare(strict_types=1);

namespace Anthropic\ValueObjects\Transporter;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A file on this machine as a stream that opens it at the first read and closes it at the end, so a directory of any size
 * is uploaded with one file open at a time. A rewind reads it again, from a fresh handle.
 *
 * @internal
 */
class LazyFileStream implements StreamInterface
{
    /**
     * @var resource|null
     */
    private mixed $handle = null;

    private int $position = 0;

    private bool $ended = false;

    public function __construct(private readonly string $path) {}

    public function __destruct()
    {
        $this->release();
    }

    public function read(int $length): string
    {
        if ($this->ended || $length < 1) {
            return '';
        }

        $handle = $this->handle();
        $bytes = fread($handle, $length);

        if ($bytes === false) {
            throw new RuntimeException('The file ['.basename($this->path).'] couldn\'t be read for the upload.');
        }

        $this->position += strlen($bytes);

        if (feof($handle)) {
            $this->close();
        }

        return $bytes;
    }

    public function eof(): bool
    {
        return $this->ended;
    }

    public function getContents(): string
    {
        $contents = '';

        while (! $this->ended) {
            $contents .= $this->read(1_048_576);
        }

        return $contents;
    }

    public function __toString(): string
    {
        $this->rewind();

        return $this->getContents();
    }

    public function close(): void
    {
        $this->release();
        $this->ended = true;
    }

    public function detach(): mixed
    {
        $handle = $this->ended ? null : $this->handle();
        $this->handle = null;
        $this->ended = true;

        return $handle;
    }

    public function getSize(): ?int
    {
        $size = is_file($this->path) ? filesize($this->path) : false;

        return $size === false ? null : $size;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        // from the current place, which the handle of a stream read to its end no longer knows
        [$offset, $whence] = $whence === SEEK_CUR ? [$this->position + $offset, SEEK_SET] : [$offset, $whence];
        $handle = $this->handle();

        if (fseek($handle, $offset, $whence) !== 0) {
            throw new RuntimeException('The file ['.basename($this->path)."] has no place {$offset} to read from.");
        }

        $this->position = (int) ftell($handle);
        $this->ended = false;
    }

    public function rewind(): void
    {
        $this->release();
        $this->position = 0;
        $this->ended = false;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('A file to upload is read-only.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function getMetadata(?string $key = null): mixed
    {
        $metadata = ['uri' => $this->path, 'mode' => 'rb', 'seekable' => true];

        return $key === null ? $metadata : ($metadata[$key] ?? null);
    }

    /**
     * @return resource
     */
    private function handle(): mixed
    {
        if ($this->handle === null) {
            $handle = is_file($this->path) ? @fopen($this->path, 'rb') : false;

            if ($handle === false) {
                throw new RuntimeException('The file ['.basename($this->path).'] can\'t be opened for the upload any more.');
            }

            $this->handle = $handle;
        }

        return $this->handle;
    }

    private function release(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
