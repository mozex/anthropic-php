<?php

declare(strict_types=1);

namespace Anthropic\ValueObjects;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\ValueObjects\Transporter\LazyFileStream;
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
     * Every file below a directory, as a skill's files go: each named with the directory's own name and its path inside
     * it (`refunds/SKILL.md`, `refunds/scripts/check.py`), joined by `/` on every system, in name order, as Python's
     * `files_from_dir()` names them, a link to the directory itself under its own name. A link inside to a directory
     * isn't followed, since it could lead back up. Dot files go too (`.env`, a `.git` directory). Each file is opened as
     * the request reaches it and closed after, so what goes is what it holds then.
     *
     * @return list<self>
     */
    public static function fromDirectory(string $directory): array
    {
        // realpath('') is the working directory, which would go whole
        if (trim($directory) === '') {
            throw new InvalidArgumentException('An upload reads a directory: none was given.');
        }

        $root = realpath($directory);

        if ($root === false || ! is_dir($root)) {
            throw new InvalidArgumentException('An upload reads a directory that exists: ['.basename($directory).'] isn\'t one.');
        }

        $name = basename(rtrim($directory, '/\\'));

        if (in_array($name, ['', '.', '..'], true)) {
            $name = basename($root);
        }

        $uploads = [];
        self::collect($root, $name, $uploads);

        if ($uploads === []) {
            throw new InvalidArgumentException('The directory ['.basename($root).'] holds no file to upload.');
        }

        return $uploads;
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

    /**
     * Adds the files below a directory whose real path it is, so a subdirectory with another real path is a link.
     *
     * @param  list<self>  $uploads
     */
    private static function collect(string $directory, string $name, array &$uploads): void
    {
        $entries = is_readable($directory) ? scandir($directory) : false;

        // a directory left out would send part of the skill as if it were all of it
        if ($entries === false) {
            throw new InvalidArgumentException("An upload reads every directory below the one given: [{$name}] can't be read.");
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if (! is_dir($path)) {
                $uploads[] = is_file($path) && is_readable($path)
                    ? new self(new LazyFileStream($path), "{$name}/{$entry}", null)
                    : throw new InvalidArgumentException("An upload reads files that exist and are readable: [{$name}/{$entry}] isn't one.");

                continue;
            }

            $real = realpath($path);

            if ($real !== false && (PHP_OS_FAMILY === 'Windows' ? strcasecmp($real, $path) === 0 : $real === $path)) {
                self::collect($path, "{$name}/{$entry}", $uploads);
            }
        }
    }
}
