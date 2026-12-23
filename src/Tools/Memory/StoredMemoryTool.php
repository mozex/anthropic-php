<?php

declare(strict_types=1);

namespace Anthropic\Tools\Memory;

use Anthropic\Exceptions\ToolError;

/**
 * The memory tool's six commands, written once over a few storage operations, so every store answers Claude with the
 * same texts: the docs' wording, and the official SDKs' where the docs show none. A store gets each path relative to
 * `/memories`, already checked: under `/memories` and nowhere above it (`..` included, `\` read as a separator too),
 * with `confine()` to refuse what only the store can see, a symlink leading out.
 */
abstract class StoredMemoryTool extends MemoryTool
{
    private const MAX_LINES = 999999;

    /**
     * How many characters of a file one `view` shows, as the tool's description tells Claude.
     */
    private const MAX_CHARACTERS = 16000;

    /**
     * The images `view` shows, as the tool's description tells Claude: by extension, then by their first bytes, so a
     * text file named `.png` is shown as text, never sent as an image the API would refuse.
     */
    private const IMAGES = ['png' => ["\x89PNG\r\n\x1a\n", 'image/png'], 'jpg' => ["\xFF\xD8\xFF", 'image/jpeg'], 'jpeg' => ["\xFF\xD8\xFF", 'image/jpeg']];

    /**
     * What's at a path: `file`, `directory`, or null for nothing (or nothing the tool may reach).
     */
    abstract protected function kind(string $path): ?string;

    abstract protected function read(string $path): string;

    /**
     * Replaces a file's contents, whole.
     */
    abstract protected function write(string $path, string $contents): void;

    /**
     * Creates a file and the directories it needs; false when something is there already.
     */
    abstract protected function createFile(string $path, string $contents): bool;

    /**
     * Deletes a file, or a directory with everything in it; a link goes, never what it leads to.
     */
    abstract protected function remove(string $path): void;

    /**
     * Moves a file or a directory where nothing is, creating the directories it needs.
     */
    abstract protected function move(string $from, string $to): void;

    /**
     * What's in a directory, by name: each entry's kind, its size (a file's), and whether it's a link (a link to a
     * directory is listed, never followed, so a link back up can't loop). An entry the tool may not reach is left out.
     *
     * @return array<string, array{kind: 'file'|'directory', size: int, link: bool}>
     */
    abstract protected function children(string $directory): array;

    /**
     * Refuses a path the store resolves somewhere else, after the path itself was checked: a symlink that leads out.
     *
     * @throws ToolError
     */
    protected function confine(string $path, string $memoryPath): void {}

    /**
     * @param  array{0: int, 1: int}|null  $viewRange
     * @return string|list<array<string, mixed>>
     */
    public function view(string $path, ?array $viewRange = null): string|array
    {
        $relative = $this->relative($path);

        return match ($this->kind($relative)) {
            'directory' => $this->listing($path, $relative),
            'file' => $this->contents($path, $relative, $viewRange),
            default => throw new ToolError("The path {$path} does not exist. Please provide a valid path."),
        };
    }

    public function create(string $path, string $fileText): string
    {
        $relative = $this->relative($path);
        $this->assertCanHold($path, $relative);

        if ($relative === '' || ! $this->createFile($relative, $fileText)) {
            throw new ToolError("Error: File {$path} already exists");
        }

        return "File created successfully at: {$path}";
    }

    public function strReplace(string $path, string $oldStr, string $newStr): string
    {
        $relative = $this->relative($path);

        // a directory has no text to replace, so it gets the docs' "does not exist"
        if ($this->kind($relative) !== 'file') {
            throw new ToolError("Error: The path {$path} does not exist. Please provide a valid path.");
        }

        $contents = $this->read($relative);
        $at = $oldStr === '' ? false : strpos($contents, $oldStr);

        if ($at === false) {
            throw new ToolError("No replacement was performed, old_str `{$oldStr}` did not appear verbatim in {$path}.");
        }

        $lines = self::linesOf($contents, $oldStr);

        if (count($lines) > 1) {
            throw new ToolError("No replacement was performed. Multiple occurrences of old_str `{$oldStr}` in lines: ".implode(', ', array_unique($lines)).'. Please ensure it is unique');
        }

        $edited = substr_replace($contents, $newStr, $at, strlen($oldStr));
        $this->write($relative, $edited);

        // two lines either side of the change
        $changed = substr_count($contents, "\n", 0, $at);
        $first = max(0, $changed - 2);

        return "The memory file has been edited. Here is the snippet showing the change (with line numbers):\n".self::text(self::numbered(array_slice(explode("\n", $edited), $first, $changed + 3 - $first), $first + 1));
    }

    public function insert(string $path, int $insertLine, string $insertText): string
    {
        $relative = $this->relative($path);

        if ($this->kind($relative) !== 'file') {
            throw new ToolError("Error: The path {$path} does not exist");
        }

        $contents = $this->read($relative);
        // a file's last newline ends its last line, and starts none
        $lines = $contents === '' ? [] : explode("\n", self::withoutLastNewline($contents));

        if ($insertLine < 0 || $insertLine > count($lines)) {
            throw new ToolError("Error: Invalid `insert_line` parameter: {$insertLine}. It should be within the range of lines of the file: [0, ".count($lines).']');
        }

        array_splice($lines, $insertLine, 0, [self::withoutLastNewline($insertText)]);
        $this->write($relative, implode("\n", $lines)."\n");

        return "The file {$path} has been edited.";
    }

    public function delete(string $path): string
    {
        $relative = $this->relative($path);

        if ($relative === '') {
            throw new ToolError('Error: Cannot delete the /memories directory itself');
        }

        if ($this->kind($relative) === null) {
            throw new ToolError("Error: The path {$path} does not exist");
        }

        $this->remove($relative);

        return "Successfully deleted {$path}";
    }

    public function rename(string $oldPath, string $newPath): string
    {
        $from = $this->relative($oldPath);
        $to = $this->relative($newPath);

        if ($from === '' || $to === '') {
            throw new ToolError('Error: Cannot rename the /memories directory itself');
        }

        if ($this->kind($from) === null) {
            throw new ToolError("Error: The path {$oldPath} does not exist");
        }

        if ($this->kind($to) !== null) {
            throw new ToolError("Error: The destination {$newPath} already exists");
        }

        if (str_starts_with("{$to}/", "{$from}/")) {
            throw new ToolError("Error: Cannot move {$oldPath} into itself");
        }

        $this->assertCanHold($newPath, $to);
        $this->move($from, $to);

        return "Successfully renamed {$oldPath} to {$newPath}";
    }

    /**
     * The path relative to `/memories` (empty for `/memories` itself), refused unless it's under it: `/memoriesX` isn't,
     * and neither is anything `..` leads out to.
     *
     * @throws ToolError
     */
    private function relative(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new ToolError('Error: The path contains a NUL byte.');
        }

        if ($path !== '/memories' && ! str_starts_with($path, '/memories/')) {
            throw new ToolError("Error: Path must start with /memories, got: {$path}");
        }

        $parts = [];

        // `\` too: a separator to some stores, so `..\..` can't climb out where `/` would be caught
        foreach (preg_split('#[/\\\\]#', substr($path, strlen('/memories'))) ?: [] as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($parts === []) {
                    throw new ToolError("Error: Path {$path} would escape /memories directory");
                }

                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        $relative = implode('/', $parts);
        $this->confine($relative, $path);

        return $relative;
    }

    /**
     * Refuses a path a file above it can't hold: Claude's mistake, answered as one, never a store's error.
     *
     * @throws ToolError
     */
    private function assertCanHold(string $path, string $relative): void
    {
        // part by part, not dirname(), which on Windows reads `C:` as a drive and stops there
        $parts = explode('/', $relative);

        for (array_pop($parts); $parts !== []; array_pop($parts)) {
            $parent = implode('/', $parts);

            if ($this->kind($parent) === 'file') {
                throw new ToolError("Error: The path {$path} can't be created, since /memories/{$parent} is a file");
            }
        }
    }

    /**
     * A file's lines, numbered, as many whole ones as the character limit takes (at least one) and then where to read on;
     * an image as an image block.
     *
     * @param  array{0: int, 1: int}|null  $viewRange
     * @return string|list<array<string, mixed>>
     */
    private function contents(string $path, string $relative, ?array $viewRange): string|array
    {
        $contents = $this->read($relative);
        [$signature, $mediaType] = self::IMAGES[strtolower(pathinfo($relative, PATHINFO_EXTENSION))] ?? [null, null];

        if ($signature !== null && $mediaType !== null && str_starts_with($contents, $signature)) {
            return [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mediaType, 'data' => base64_encode($contents)]]];
        }

        $lines = explode("\n", $contents);

        if (count($lines) > self::MAX_LINES) {
            throw new ToolError("File {$path} exceeds maximum line limit of 999,999 lines.");
        }

        $total = count($lines);
        $first = 0;

        if ($viewRange !== null) {
            $first = max(1, $viewRange[0]) - 1;
            $lines = array_slice($lines, $first, $viewRange[1] === -1 ? null : max(0, $viewRange[1] - $first));
        }

        $shown = self::withinLimit($lines);
        $last = $first + $shown;
        $more = $shown === count($lines) ? '' : "\n\n[Lines ".($first + 1)." to {$last} of {$total}: a view stops at ".number_format(self::MAX_CHARACTERS).' characters. Read on with a view_range that starts at '.($last + 1).'.]';

        return "Here's the content of {$path} with line numbers:\n".self::text(self::numbered(array_slice($lines, 0, $shown), $first + 1)).$more;
    }

    /**
     * How many of the lines the character limit takes, whole: at least one, so a long line can still be read.
     *
     * @param  list<string>  $lines
     */
    private static function withinLimit(array $lines): int
    {
        // the last line has no break to count
        $characters = -1;

        foreach ($lines as $index => $line) {
            // each character of the text as sent has one byte that isn't a continuation
            $characters += (int) preg_match_all('/[^\x80-\xBF]/', self::text($line)) + 1;

            if ($characters > self::MAX_CHARACTERS && $index > 0) {
                return $index;
            }
        }

        return count($lines);
    }

    private function listing(string $path, string $relative): string
    {
        $shown = rtrim($path, '/');
        [$total, $entries] = $this->walk($relative, '', 1);
        $lines = [self::formatted($total)."\t{$shown}"];

        foreach ($entries as [$size, $entry]) {
            $lines[] = "{$size}\t{$shown}/{$entry}";
        }

        return self::text("Here're the files and directories up to 2 levels deep in {$path}, excluding hidden items and node_modules:\n".implode("\n", $lines));
    }

    /**
     * A directory's size, its files' all the way down (never through a link), and its entries two levels deep, by name,
     * hidden ones and `node_modules` left out: one `children()` call for each directory, a request on S3.
     *
     * @return array{0: int, 1: list<array{0: string, 1: string}>}
     */
    private function walk(string $directory, string $prefix, int $depth): array
    {
        $children = $this->children($directory);
        ksort($children, SORT_STRING);
        $total = 0;
        $entries = [];

        foreach ($children as $name => $child) {
            $name = (string) $name;
            $listed = $depth <= 2 && ! str_starts_with($name, '.') && $name !== 'node_modules';
            $shown = $prefix === '' ? $name : "{$prefix}/{$name}";

            if ($child['kind'] === 'file') {
                $total += $child['size'];

                if ($listed) {
                    $entries[] = [self::formatted($child['size']), $shown];
                }

                continue;
            }

            // a link to a directory is listed, never followed, so a link back up can't loop
            [$size, $inner] = $child['link'] ? [0, []] : $this->walk($directory === '' ? $name : "{$directory}/{$name}", $shown, $depth + 1);
            $total += $size;

            if ($listed) {
                $entries[] = [self::formatted($size), "{$shown}/"];
                array_push($entries, ...$inner);
            }
        }

        return [$total, $entries];
    }

    /**
     * A size as the docs show one: `512B`, `1.5K`, `4.0K`.
     */
    private static function formatted(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes}B";
        }

        $size = $bytes / 1024;
        $units = ['K', 'M', 'G', 'T'];
        $unit = 0;

        // rounded first, so 1,048,575 bytes is 1.0M, not 1024.0K
        while (round($size, 1) >= 1024 && $unit < 3) {
            $size /= 1024;
            $unit++;
        }

        return number_format($size, 1, '.', '').$units[$unit];
    }

    /**
     * Text for the request, which goes out as JSON: a byte that isn't UTF-8 (a file that isn't text, a name) becomes
     * U+FFFD, where it would fail the next request.
     */
    private static function text(string $text): string
    {
        return preg_match('//u', $text) === 1 ? $text : htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }

    /**
     * The lines `old_str` starts on, once per occurrence.
     *
     * @return list<int>
     */
    private static function linesOf(string $contents, string $oldStr): array
    {
        $lines = [];
        $offset = 0;

        while (($at = strpos($contents, $oldStr, $offset)) !== false) {
            $lines[] = substr_count($contents, "\n", 0, $at) + 1;
            $offset = $at + strlen($oldStr);
        }

        return $lines;
    }

    private static function withoutLastNewline(string $text): string
    {
        return str_ends_with($text, "\n") ? substr($text, 0, -1) : $text;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function numbered(array $lines, int $first): string
    {
        return implode("\n", array_map(fn (string $line, int $index): string => str_pad((string) ($first + $index), 6, ' ', STR_PAD_LEFT)."\t".$line, $lines, array_keys($lines)));
    }
}
