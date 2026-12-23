<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\ToolsetException;

/**
 * Uploads only from the directories you name, as the official SDKs' file policy: a path is refused before the disk is
 * touched when it's empty, holds a NUL, runs past 4,096 characters, has a `..` part, or is a Windows UNC or device
 * path; then it's resolved, symlinks and Windows junctions followed, and must still be under
 * a resolved root (by whole parts, without regard to case on Windows). The driver gets the resolved path. A download's
 * path reaches Claude only with `exposeDownloadPaths`, and only when it's really in `downloadDir`. No refusal names a
 * path.
 */
class LocalFilePolicy implements FilePolicy
{
    private const MAX_PATH = 4096;

    /**
     * The roots, resolved.
     *
     * @var list<string>
     */
    private readonly array $roots;

    /**
     * The roots as given, made absolute, for the check on a path's words before the disk is touched.
     *
     * @var list<string>
     */
    private readonly array $givenRoots;

    /**
     * @param  list<string>  $uploadRoots  the directories uploads may come from; none refuses every upload
     * @param  list<string>  $uploadDocumentIds  the documents Claude may upload by ID; none refuses every one
     */
    public function __construct(
        array $uploadRoots = [],
        private readonly ?string $downloadDir = null,
        private readonly bool $exposeDownloadPaths = false,
        private readonly array $uploadDocumentIds = [],
    ) {
        // the roots are read as the uploads are (checked()), or a link moved by a deploy would put the two apart
        clearstatcache(true);

        $roots = $given = [];

        foreach ($uploadRoots as $root) {
            $real = trim($root) === '' ? false : realpath($root);

            if ($real === false || ! is_dir($real)) {
                throw new ToolsetException('Every upload root must be a directory that exists.');
            }

            $roots[] = $real;
            $given[] = self::absolute($root);
        }

        $this->roots = $roots;
        $this->givenRoots = $given;

        // a download landing among the uploads could be sent back out: compared as written too, since the download
        // directory may not exist yet
        if ($downloadDir !== null) {
            // '' reads as the working directory, any file of which would then count as a download
            if (trim($downloadDir) === '') {
                throw new ToolsetException('The download directory is blank: give its path, or null for none.');
            }

            $download = realpath($downloadDir);
            $paths = [self::absolute($downloadDir), ...($download === false ? [] : [$download])];

            foreach ([...$roots, ...$given] as $root) {
                foreach ($paths as $path) {
                    if (self::under($path, $root, true) || self::under($root, $path, true)) {
                        throw new ToolsetException('The download directory can\'t be an upload root, inside one, or hold one.');
                    }
                }
            }
        }
    }

    public function uploadPaths(array $paths): array
    {
        if ($this->roots === []) {
            throw new ToolError('file_upload has no configured upload roots');
        }

        return array_map($this->checked(...), $paths);
    }

    public function allowsDocument(string $documentId): bool
    {
        return in_array($documentId, $this->uploadDocumentIds, true);
    }

    public function showsDownload(string $path): bool
    {
        if (! $this->exposeDownloadPaths || $this->downloadDir === null) {
            return false;
        }

        // as in checked()
        clearstatcache(true);

        $directory = realpath($this->downloadDir);
        $real = realpath($path);

        return $directory !== false && $real !== false && self::under($real, $directory);
    }

    private function checked(string $path): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new ToolError('file_upload path is empty or contains a NUL byte');
        }

        if (strlen($path) > self::MAX_PATH) {
            throw new ToolError('file_upload path is too long');
        }

        if (in_array('..', preg_split('#[/\\\\]#', $path) ?: [], true)) {
            throw new ToolError("file_upload path must not contain a '..' component");
        }

        // two leading separators of either kind: a UNC or device path to Windows; and a path is under a root by its
        // words before the disk is touched, so Claude can't make it resolve (or mount) a path of its choosing
        $absolute = self::absolute($path);
        $lexical = preg_match('#^[/\\\\]{2}#', $path) !== 1 && array_filter([...$this->roots, ...$this->givenRoots], fn (string $root): bool => self::under($absolute, $root)) !== [];
        // PHP remembers where a path led for two minutes, which would let a link planted since pass
        clearstatcache(true);
        $real = $lexical ? realpath($path) : false;

        foreach ($this->roots as $root) {
            if ($real !== false && self::under($real, $root)) {
                return $real;
            }
        }

        throw new ToolError('file_upload path is outside the configured upload roots');
    }

    /**
     * Whether a path is a directory or inside it, by whole parts (without regard to case on Windows, or when asked).
     */
    private static function under(string $path, string $directory, bool $anyCase = false): bool
    {
        [$path, $directory] = [str_replace('\\', '/', $path), rtrim(str_replace('\\', '/', $directory), '/')];

        if ($anyCase || PHP_OS_FAMILY === 'Windows') {
            [$path, $directory] = [strtolower($path), strtolower($directory)];
        }

        return $path === $directory || str_starts_with($path, $directory.'/');
    }

    /**
     * A path made absolute against the working directory, as the system would read it.
     */
    private static function absolute(string $path): string
    {
        $absolute = preg_match('#^([/\\\\]|[A-Za-z]:[/\\\\])#', $path) === 1;
        $path = $absolute ? $path : rtrim((string) getcwd(), '/\\').DIRECTORY_SEPARATOR.$path;

        // its `.` parts and repeated separators folded, as the system reads them (a `..` is refused before)
        $prefix = match (true) {
            preg_match('#^[/\\\\]{2}#', $path) === 1 => '//',
            preg_match('#^[/\\\\]#', $path) === 1 => '/',
            default => '',
        };
        $parts = array_filter(preg_split('#[/\\\\]+#', $path) ?: [], fn (string $part): bool => $part !== '.' && $part !== '');

        return $prefix.implode('/', $parts);
    }
}
