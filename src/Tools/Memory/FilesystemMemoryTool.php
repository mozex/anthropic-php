<?php

declare(strict_types=1);

namespace Anthropic\Tools\Memory;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use RuntimeException;

/**
 * The memory tool on a directory: `/memories` is `{basePath}/memories`, created if it's missing (owner-only, 0700, where
 * the system has modes), with files created 0600. Pass an absolute path: a relative one resolves against the working
 * directory, which under PHP-FPM is the public one. An edit goes through a temporary file renamed over the old, so a
 * crash leaves the old text or the new, never half; a create that fails leaves no file. A path whose deepest existing
 * part resolves outside the directory, through a symlink or a Windows junction, is refused, and so is a dangling link;
 * a listing never follows a link to a directory, and a delete removes a link, never what it leads to. A failure to
 * read or write names the path under `/memories`, never the directory on disk.
 */
class FilesystemMemoryTool extends StoredMemoryTool
{
    /**
     * The real path of `{basePath}/memories`.
     */
    private readonly string $root;

    /**
     * @param  array<string, mixed>  $options  the definition's other keys, as they are
     */
    public function __construct(string $basePath = './memory', array $options = [])
    {
        parent::__construct($options);

        // a setting that's missing would otherwise put the notes at the root of the filesystem
        if (trim($basePath) === '') {
            throw new InvalidArgumentException('The memory tool needs a base path: a blank one was given.');
        }

        $directory = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'memories';

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("The memory directory can't be created in {$basePath}.");
        }

        $root = realpath($directory);

        if ($root === false) {
            throw new RuntimeException("The memory directory in {$basePath} can't be resolved.");
        }

        $this->root = $root;
    }

    protected function confine(string $path, string $memoryPath): void
    {
        // a Windows path with `:` names a file's hidden stream, out of every listing
        if (PHP_OS_FAMILY === 'Windows' && str_contains($path, ':')) {
            throw new ToolError("Error: The path {$memoryPath} can't contain `:` on this system.");
        }

        // PHP remembers where a path led for two minutes, which would let a link planted since pass
        clearstatcache(true);

        $full = $this->full($path);

        // the deepest part of the path that's there resolves inside, so no symlink on the way leads out
        while (! is_link($full) && ! file_exists($full)) {
            $full = dirname($full);
        }

        $real = realpath($full);

        if ($real === false || ! $this->inside($real)) {
            throw new ToolError('Error: Path would escape /memories directory via symlink');
        }
    }

    protected function kind(string $path): ?string
    {
        // judged where it really is: a symlink, or a Windows junction (no link to is_link()), is followed only while it
        // stays inside
        $real = realpath($this->full($path));

        return match (true) {
            $real === false, ! $this->inside($real) => null,
            is_dir($real) => 'directory',
            is_file($real) => 'file',
            default => null,
        };
    }

    protected function read(string $path): string
    {
        $contents = @file_get_contents($this->full($path));

        return $contents === false ? throw $this->failed('read', $path) : $contents;
    }

    protected function write(string $path, string $contents): void
    {
        $full = $this->full($path);
        $temporary = dirname($full).DIRECTORY_SEPARATOR.'.tmp-'.bin2hex(random_bytes(8));

        if (! $this->writeNew($temporary, $contents) || ! @rename($temporary, $full)) {
            @unlink($temporary);

            throw $this->failed('write', $path);
        }
    }

    protected function createFile(string $path, string $contents): bool
    {
        $full = $this->full($path);

        // checked first so the usual answer warns of nothing; the exclusive open still settles a race
        if ($this->occupied($full)) {
            return false;
        }

        $this->directory(dirname($full), $path);

        if ($this->writeNew($full, $contents)) {
            return true;
        }

        return $this->occupied($full) ? false : throw $this->failed('create', $path);
    }

    protected function remove(string $path): void
    {
        if (! $this->removeTree($this->full($path))) {
            throw $this->failed('delete', $path);
        }
    }

    protected function move(string $from, string $to): void
    {
        $target = $this->full($to);
        $this->directory(dirname($target), $to);

        if (! @rename($this->full($from), $target)) {
            throw $this->failed('move', $from);
        }
    }

    protected function children(string $directory): array
    {
        $full = $this->full($directory);
        $names = @scandir($full);

        if ($names === false) {
            throw $this->failed('list', $directory);
        }

        $children = [];

        foreach (array_diff($names, ['.', '..']) as $name) {
            $child = $full.DIRECTORY_SEPARATOR.$name;
            $real = realpath($child);

            if ($real === false || ! $this->inside($real) || (! is_dir($real) && ! is_file($real))) {
                continue;
            }

            $size = is_file($real) ? @filesize($real) : 0;
            $children[$name] = ['kind' => is_dir($real) ? 'directory' : 'file', 'size' => $size === false ? 0 : $size, 'link' => $this->isLink($child)];
        }

        return $children;
    }

    private function full(string $path): string
    {
        return $path === '' ? $this->root : $this->root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    private function inside(string $real): bool
    {
        return $real === $this->root || str_starts_with($real, $this->root.DIRECTORY_SEPARATOR);
    }

    /**
     * Whether a path is a link: a symlink, or a Windows junction, which `is_link()` doesn't see but `realpath()` follows.
     */
    private function isLink(string $full): bool
    {
        if (is_link($full)) {
            return true;
        }

        $real = realpath($full);
        $parent = realpath(dirname($full));

        if ($real === false || $parent === false) {
            return false;
        }

        $own = $parent.DIRECTORY_SEPARATOR.basename($full);

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($real, $own) !== 0 : $real !== $own;
    }

    /**
     * Removes a file, a link (never what it leads to), or a directory with what's in it.
     */
    private function removeTree(string $full): bool
    {
        $real = realpath($full);

        // a link, or a directory swapped for one since it was checked (its real path outside), goes alone
        if ($this->isLink($full) || $real === false || ! is_dir($real) || ! $this->inside($real)) {
            // a link to a directory on Windows, a junction too (a dangling one has no real path), is removed as a
            // directory; elsewhere as a file
            return PHP_OS_FAMILY === 'Windows' && ($real === false || is_dir($real)) ? @rmdir($full) || @unlink($full) : @unlink($full);
        }

        $names = @scandir($full);

        if ($names === false) {
            return false;
        }

        foreach (array_diff($names, ['.', '..']) as $name) {
            if (! $this->removeTree($full.DIRECTORY_SEPARATOR.$name)) {
                return false;
            }
        }

        return @rmdir($full);
    }

    /**
     * Whether something is at a path, a dangling symlink included.
     */
    private function occupied(string $full): bool
    {
        clearstatcache(true, $full);

        return is_link($full) || file_exists($full);
    }

    /**
     * Writes a file that mustn't exist yet (a symlink there counts), owner-only, synced to the disk; one this call made
     * and couldn't finish is removed.
     */
    private function writeNew(string $full, string $contents): bool
    {
        $handle = @fopen($full, 'x');

        if ($handle === false) {
            return false;
        }

        @chmod($full, 0600);
        $written = true;

        try {
            for ($offset = 0; $offset < strlen($contents); $offset += $bytes) {
                $bytes = @fwrite($handle, substr($contents, $offset));

                if ($bytes === false || $bytes === 0) {
                    $written = false;

                    break;
                }
            }

            $written = $written && @fsync($handle);
        } finally {
            fclose($handle);
        }

        if (! $written) {
            @unlink($full);
        }

        return $written;
    }

    private function directory(string $full, string $path): void
    {
        if (! is_dir($full) && ! @mkdir($full, 0700, true) && ! is_dir($full)) {
            throw $this->failed('create the directories of', $path);
        }
    }

    private function failed(string $action, string $path): RuntimeException
    {
        return new RuntimeException("The memory tool couldn't {$action} /memories".($path === '' ? '' : "/{$path}").'.');
    }
}
