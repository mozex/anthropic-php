<?php

declare(strict_types=1);

namespace Anthropic\Tools\Memory;

use Anthropic\Contracts\ToolContract;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Responses\Messages\CreateResponseContent;

/**
 * The memory tool (`memory_20250818`): Claude keeps notes in files under a virtual `/memories` directory, and this
 * handler runs its six commands against storage you control. Extend `StoredMemoryTool` to put the files somewhere
 * (`FilesystemMemoryTool` keeps them in a directory), or this class to run the commands yourself, against a database
 * say. A command answers with its text; one that can't be done throws a `ToolError` with the text Claude gets back,
 * the docs' wording, and `result()` sends it with `is_error: true`.
 */
abstract class MemoryTool implements ToolContract
{
    /**
     * @param  array<string, mixed>  $options  the definition's other keys, as they are (`cache_control`, `defer_loading`,
     *                                         `allowed_callers`, `input_examples`, `strict`)
     */
    public function __construct(public readonly array $options = [])
    {
        if (array_key_exists('type', $options) || array_key_exists('name', $options)) {
            throw new InvalidArgumentException('The memory tool\'s type and name are fixed: memory_20250818, memory.');
        }
    }

    /**
     * Shows a directory's files and directories, two levels deep, or a file's lines, numbered.
     *
     * @param  array{0: int, 1: int}|null  $viewRange  the first and last line, `-1` for the end
     * @return string|list<array<string, mixed>>
     *
     * @throws ToolError
     */
    abstract public function view(string $path, ?array $viewRange = null): string|array;

    /**
     * Creates a file, never over one that exists.
     *
     * @return string|list<array<string, mixed>>
     *
     * @throws ToolError
     */
    abstract public function create(string $path, string $fileText): string|array;

    /**
     * Replaces the one occurrence of a text in a file.
     *
     * @return string|list<array<string, mixed>>
     *
     * @throws ToolError
     */
    abstract public function strReplace(string $path, string $oldStr, string $newStr): string|array;

    /**
     * Inserts a text after a line of a file, `0` for its start.
     *
     * @return string|list<array<string, mixed>>
     *
     * @throws ToolError
     */
    abstract public function insert(string $path, int $insertLine, string $insertText): string|array;

    /**
     * Deletes a file, or a directory with everything in it.
     *
     * @return string|list<array<string, mixed>>
     *
     * @throws ToolError
     */
    abstract public function delete(string $path): string|array;

    /**
     * Renames or moves a file or a directory, never over one that exists.
     *
     * @return string|list<array<string, mixed>>
     *
     * @throws ToolError
     */
    abstract public function rename(string $oldPath, string $newPath): string|array;

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['type' => 'memory_20250818', 'name' => 'memory', ...$this->options];
    }

    /**
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     */
    public function handles(CreateResponseContent|array $toolUse): bool
    {
        $block = $toolUse instanceof CreateResponseContent ? ['type' => $toolUse->type, 'name' => $toolUse->name, 'toolset_name' => $toolUse->toolset_name] : $toolUse;

        return ($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === 'memory' && ($block['toolset_name'] ?? null) === null;
    }

    /**
     * Runs the call's command and answers it: its text, or a `ToolError`'s with `is_error: true`. Any other exception
     * propagates, as `Tool::result()` lets it.
     *
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     * @return array<string, mixed>
     */
    public function result(CreateResponseContent|array $toolUse): array
    {
        $block = $toolUse instanceof CreateResponseContent ? $toolUse->toArray() : $toolUse;
        $result = ['type' => 'tool_result', 'tool_use_id' => is_string($block['id'] ?? null) ? $block['id'] : ''];

        try {
            return [...$result, 'content' => $this->run(is_array($block['input'] ?? null) ? $block['input'] : [])];
        } catch (ToolError $e) {
            return [...$result, 'content' => $e->resultContent(), 'is_error' => true];
        }
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return string|list<array<string, mixed>>
     *
     * @throws ToolError
     */
    private function run(array $input): string|array
    {
        $command = is_string($input['command'] ?? null) ? $input['command'] : '';
        $string = fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : throw new ToolError("Error: The {$command} command needs a `{$key}` string.");

        return match ($command) {
            'view' => $this->view($string('path'), self::viewRange($input['view_range'] ?? null)),
            'create' => $this->create($string('path'), $string('file_text')),
            // the docs make new_str optional: none removes old_str
            'str_replace' => $this->strReplace($string('path'), $string('old_str'), is_string($input['new_str'] ?? null) ? $input['new_str'] : ''),
            'insert' => $this->insert($string('path'), is_int($input['insert_line'] ?? null) ? $input['insert_line'] : throw new ToolError('Error: The insert command needs an `insert_line` integer.'), $string('insert_text')),
            'delete' => $this->delete($string('path')),
            'rename' => $this->rename($string('old_path'), $string('new_path')),
            default => throw new ToolError("Error: Unknown memory command: {$command}"),
        };
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private static function viewRange(mixed $range): ?array
    {
        return is_array($range) && is_int($range[0] ?? null) && is_int($range[1] ?? null) ? [$range[0], $range[1]] : null;
    }
}
