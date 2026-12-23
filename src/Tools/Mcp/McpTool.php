<?php

declare(strict_types=1);

namespace Anthropic\Tools\Mcp;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\ToolError;
use Anthropic\Exceptions\UnsupportedMcpValueException;
use Anthropic\Responses\Messages\CreateResponseContent;
use Anthropic\Tools\Tool;
use Closure;

/**
 * A tool on an MCP server, for the tool runner (`Mcp::tool()` builds it). Its definition is the server's, and each call
 * goes to the server as Claude made it, unchecked here, since the server checks its own input. The server's result
 * becomes the `tool_result`: its content as blocks, an error with `is_error`. To log or guard its calls, wrap the closure
 * they go through: the runner gives any other `ToolContract`, one around this tool too, plain arrays, where `{}` is `[]`.
 */
class McpTool extends Tool
{
    /**
     * @param  string  $serverName  the name the server knows the tool by, where `$name` is what Claude calls
     * @param  array<array-key, mixed>  $inputSchema
     * @param  array<string, mixed>  $options
     * @param  Closure(string, array<string, mixed>): array<array-key, mixed>  $send
     */
    protected function __construct(string $name, private readonly string $serverName, ?string $description, array $inputSchema, array $options, private readonly Closure $send)
    {
        parent::__construct($name, $description, $inputSchema, $options, $send, null);
    }

    /**
     * @param  array<array-key, mixed>  $definition  an MCP tool definition (`name`, `description`, `inputSchema`)
     * @param  Closure(string, array<string, mixed>): array<array-key, mixed>  $send
     * @param  array<string, mixed>  $options
     * @param  string  $prefix  put before the server's name for the tool, which each call still goes by
     */
    public static function fromDefinition(array $definition, Closure $send, array $options = [], string $prefix = ''): self
    {
        $serverName = $definition['name'] ?? null;
        $name = is_string($serverName) ? $prefix.$serverName : $serverName;
        $schema = $definition['inputSchema'] ?? null;
        $description = $definition['description'] ?? null;

        if (! is_string($serverName) || ! is_string($name) || preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException('['.(is_string($name) ? $name : get_debug_type($name))."] isn't a tool name the API takes: 1 to 128 letters, digits, underscores and hyphens. Leave the MCP tool out of the tools you pass.");
        }

        if (! is_array($schema) || ($schema['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException("The [{$name}] MCP tool's inputSchema is an object schema (`type: object`), as MCP and the API take it.");
        }

        foreach (['name', 'description', 'input_schema'] as $key) {
            if (array_key_exists($key, $options)) {
                throw new InvalidArgumentException("The MCP tool's {$key} comes from its definition, not an option.");
            }
        }

        return new self($name, $serverName, is_string($description) ? $description : null, $schema, $options, $send);
    }

    /**
     * Its name where the server describes nothing, as the guide on wrapping an MCP server has it.
     */
    protected function agentDescription(): ?string
    {
        return ($this->description ?? '') === '' ? $this->name : $this->description;
    }

    /**
     * @param  CreateResponseContent|array<array-key, mixed>  $toolUse
     * @return array<string, mixed>
     */
    public function result(CreateResponseContent|array $toolUse): array
    {
        // its array holds the input's empty objects, which `$toolUse->input` has as `[]`
        return parent::result($toolUse instanceof CreateResponseContent ? $toolUse->toArray() : $toolUse);
    }

    /**
     * Sends a call to the server, and reads its result: the content as blocks (`structuredContent` as its JSON when the
     * result has no content; an empty object nested in it reads `[]`, as PHP decoded it), or a `ToolError` holding the
     * blocks when the server reports an error. The arguments are the input as it's given: a reply's block holds each empty
     * object as an `ArrayObject`, which goes out as `{}` again, where its `$block->input` has `[]` for it, so `result()`
     * with the block sends exactly what Claude wrote. The client sends them as a JSON object (`(object) $arguments`), since
     * an input without arguments is `[]`.
     *
     * @param  array<array-key, mixed>  $input
     * @return string|list<array<string, mixed>>|null
     *
     * @throws ToolError
     * @throws UnsupportedMcpValueException
     */
    public function call(array $input): string|array|null
    {
        // a JSON object's names are strings: typed so here, while PHP keeps a name of digits as an int key, which
        // `(object)` sends as the name again
        $arguments = [];

        foreach ($input as $name => $value) {
            $arguments[(string) $name] = $value;
        }

        $result = ($this->send)($this->serverName, $arguments);
        $content = $result['content'] ?? [];

        if (! is_array($content) || ! array_is_list($content)) {
            throw new UnsupportedMcpValueException("The [{$this->name}] MCP tool's result has no content list.");
        }

        $blocks = array_map(fn (mixed $item): array => is_array($item) ? Mcp::content($item) : throw new UnsupportedMcpValueException('Unsupported MCP content type: '.get_debug_type($item)), $content);

        if (($result['isError'] ?? false) === true) {
            throw new ToolError($blocks === [] ? 'MCP tool reported an error' : $blocks);
        }

        // MCP's structured content is an object, which a server needn't repeat as text
        $structured = $result['structuredContent'] ?? null;

        if ($blocks === [] && is_array($structured)) {
            return $structured === [] ? '{}' : json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }

        return $blocks === [] ? null : $blocks;
    }
}
