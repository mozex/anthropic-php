<?php

declare(strict_types=1);

namespace Anthropic\ValueObjects;

use Anthropic\Exceptions\InvalidArgumentException;
use Http\Discovery\Psr17Factory;
use Psr\Http\Message\StreamInterface;

/**
 * A file part for a multipart upload, with the name and content type it goes under: from bytes in memory, a stream (a
 * PHP resource or a PSR-7 stream), or a path, copied into the request body as it's built (a temporary stream, in memory
 * up to 2 MB and in a temporary file beyond). The name is sent as it is, a directory path included (`my-skill/SKILL.md`,
 * as a skill's files go); a quote and a backslash in it are escaped and a line break dropped, so a name a user chose
 * can't add a header. Without a content type, the API detects it.
 */
class Upload
{
    /**
     * @param  StreamInterface  $stream  the part's bytes
     */
    private function __construct(
        public readonly StreamInterface $stream,
        public readonly string $filename,
        public readonly ?string $contentType,
    ) {
        if (trim($filename) === '') {
            throw new InvalidArgumentException('An upload needs a filename.');
        }
    }

    /**
     * A file from bytes in memory.
     */
    public static function fromString(string $contents, string $filename, ?string $contentType = null): self
    {
        return new self((new Psr17Factory)->createStream($contents), $filename, $contentType);
    }

    /**
     * A file from a stream, read as it's sent; without a filename, the stream's own path names it.
     *
     * @param  resource|StreamInterface  $stream
     */
    public static function fromStream(mixed $stream, ?string $filename = null, ?string $contentType = null): self
    {
        $stream = match (true) {
            $stream instanceof StreamInterface => $stream,
            is_resource($stream) => (new Psr17Factory)->createStreamFromResource($stream),
            default => throw new InvalidArgumentException('An upload reads a PHP stream resource or a PSR-7 stream, '.get_debug_type($stream).' given.'),
        };

        $uri = $stream->getMetadata('uri');

        return new self($stream, $filename ?? (is_string($uri) ? basename($uri) : ''), $contentType);
    }

    /**
     * A file from a path on this machine, named by its last part unless given another name.
     */
    public static function fromPath(string $path, ?string $filename = null, ?string $contentType = null): self
    {
        $handle = is_file($path) && is_readable($path) ? fopen($path, 'rb') : false;

        if ($handle === false) {
            throw new InvalidArgumentException('An upload reads a file that exists and is readable: ['.basename($path).'] isn\'t one.');
        }

        return self::fromStream($handle, $filename ?? basename($path), $contentType);
    }

    /**
     * The part's headers: its name in `Content-Disposition`, whole (a multipart builder keeps only a path's last part
     * otherwise), and its content type when it has one (a blank one is none).
     *
     * @return array<string, string>
     */
    public function headers(string $name): array
    {
        $escape = fn (string $value): string => strtr($value, ['"' => '%22', '\\' => '%5C', "\r" => '', "\n" => '']);

        $headers = ['Content-Disposition' => sprintf('form-data; name="%s"; filename="%s"', $escape($name), $escape($this->filename))];

        if ($this->contentType !== null && trim($this->contentType) !== '') {
            $headers['Content-Type'] = strtr($this->contentType, ["\r" => '', "\n" => '']);
        }

        return $headers;
    }
}
