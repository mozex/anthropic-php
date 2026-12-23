<?php

declare(strict_types=1);

namespace Anthropic\Tools\Mcp;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\UnsupportedMcpValueException;
use Anthropic\ValueObjects\Upload;
use Closure;

/**
 * Turns what an MCP server sends into what the Messages API takes: its tools into tools for the tool runner, its prompt
 * messages into messages, its content and resources into content blocks. Everything comes in the MCP specification's
 * shapes as arrays (the `tools/list`, `tools/call`, `prompts/get` and `resources/read` results, as the arrays laravel/mcp's
 * results hold), and the rules and error texts are the official SDKs' MCP helpers'.
 */
class Mcp
{
    /**
     * The image types the API reads.
     */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /**
     * A tool for the tool runner from an MCP tool definition (`name`, `description`, `inputSchema`), whose calls go to
     * `$call` with the tool's name and Claude's input; it returns the `tools/call` result (`content`, `isError`,
     * `structuredContent`).
     *
     * @param  array<array-key, mixed>  $definition
     * @param  Closure(string, array<string, mixed>): array<array-key, mixed>  $call
     * @param  array<string, mixed>  $options  the definition's other keys, as `Tool::make()` takes them (`cache_control`,
     *                                         `defer_loading`, `strict`, ...)
     * @param  string  $prefix  put before the tool's name for Claude (`github_`), since the API takes each name once and
     *                          two servers can share one; `$call` still gets the server's own
     */
    public static function tool(array $definition, Closure $call, array $options = [], string $prefix = ''): McpTool
    {
        return McpTool::fromDefinition($definition, $call, $options, $prefix);
    }

    /**
     * Tools for the tool runner from a `tools/list` result's `tools`, each calling through `$call`.
     *
     * @param  iterable<array<array-key, mixed>>  $definitions
     * @param  Closure(string, array<string, mixed>): array<array-key, mixed>  $call
     * @param  array<string, mixed>  $options  as `tool()` takes them, for every tool
     * @param  string  $prefix  as `tool()` takes it, for every tool
     * @return list<McpTool>
     */
    public static function tools(iterable $definitions, Closure $call, array $options = [], string $prefix = ''): array
    {
        $tools = [];

        foreach ($definitions as $definition) {
            $tools[] = self::tool($definition, $call, $options, $prefix);
        }

        return $tools;
    }

    /**
     * A message from an MCP prompt message (`role`, `content`).
     *
     * @param  array<array-key, mixed>  $message
     * @param  array<string, mixed>  $options  as `content()` takes them
     * @return array{role: string, content: list<array<string, mixed>>}
     */
    public static function message(array $message, array $options = []): array
    {
        if (! is_string($message['role'] ?? null) || ! is_array($message['content'] ?? null)) {
            throw new UnsupportedMcpValueException('An MCP prompt message needs its role and content.');
        }

        return ['role' => $message['role'], 'content' => [self::content($message['content'], $options)]];
    }

    /**
     * Messages from a `prompts/get` result's `messages`.
     *
     * @param  iterable<array<array-key, mixed>>  $messages
     * @param  array<string, mixed>  $options  as `content()` takes them
     * @return list<array{role: string, content: list<array<string, mixed>>}>
     */
    public static function messages(iterable $messages, array $options = []): array
    {
        $converted = [];

        foreach ($messages as $message) {
            $converted[] = self::message($message, $options);
        }

        return $converted;
    }

    /**
     * A content block from an MCP content item: text, an image of a type the API reads, or an embedded resource (as
     * `resourceToContent()` reads one). Audio and a resource link throw: read a link with the MCP client first.
     *
     * @param  array<array-key, mixed>  $content
     * @param  array<string, mixed>  $options  the block's other keys, as they are (`cache_control`, a document's `title`)
     * @return array<string, mixed>
     */
    public static function content(array $content, array $options = []): array
    {
        foreach (['type', 'text', 'source'] as $key) {
            if (array_key_exists($key, $options)) {
                throw new InvalidArgumentException("A block's {$key} comes from the MCP content, not an option.");
            }
        }

        $type = $content['type'] ?? null;

        return match ($type) {
            'text' => [
                'type' => 'text',
                'text' => is_string($content['text'] ?? null) ? self::utf8($content['text']) : json_encode($content['text'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                ...$options,
            ],
            'image' => self::image($content, $options),
            'resource' => self::resource(is_array($content['resource'] ?? null) ? $content['resource'] : [], $options),
            default => throw new UnsupportedMcpValueException('Unsupported MCP content type: '.(is_string($type) ? $type : get_debug_type($type))),
        };
    }

    /**
     * A content block from a `resources/read` result: its first item of a type the API reads, an image (from its
     * `blob`), a PDF (from its `blob`) or text (`text/*`, or no type) as a text document.
     *
     * @param  array<array-key, mixed>  $result
     * @param  array<string, mixed>  $options  as `content()` takes them
     * @return array<string, mixed>
     */
    public static function resourceToContent(array $result, array $options = []): array
    {
        $contents = array_filter(is_array($result['contents'] ?? null) ? $result['contents'] : [], is_array(...));

        if ($contents === []) {
            throw new UnsupportedMcpValueException('Resource contents array must contain at least one item');
        }

        foreach ($contents as $resource) {
            $mimeType = self::mimeType($resource);

            if ($mimeType === null || str_starts_with($mimeType, 'text/') || $mimeType === 'application/pdf' || in_array($mimeType, self::IMAGE_TYPES, true)) {
                return self::content(['type' => 'resource', 'resource' => $resource], $options);
            }
        }

        $available = implode(', ', array_filter(array_map(self::mimeType(...), $contents), is_string(...)));

        throw new UnsupportedMcpValueException("No supported MIME type found in resource contents. Available: {$available}");
    }

    /**
     * A file for `files()->upload()` from a `resources/read` result: its first item, whatever its type, named by its
     * URI's last part (else `file`), its bytes from its base64 `blob` or its `text`, and its `mimeType` when it has one
     * (else the API detects it).
     *
     * @param  array<array-key, mixed>  $result
     */
    public static function resourceToFile(array $result): Upload
    {
        $contents = array_values(array_filter(is_array($result['contents'] ?? null) ? $result['contents'] : [], is_array(...)));
        $resource = $contents[0] ?? null;

        if (! is_array($resource)) {
            throw new UnsupportedMcpValueException('Resource contents array must contain at least one item');
        }

        $uri = self::string($resource, 'uri');
        $path = parse_url($uri, PHP_URL_PATH);
        $name = is_string($path) && basename($path) !== '' ? basename($path) : 'file';

        $bytes = match (true) {
            is_string($resource['blob'] ?? null) => base64_decode($resource['blob'], true),
            is_string($resource['text'] ?? null) => $resource['text'],
            default => throw new UnsupportedMcpValueException("Unsupported resource contents type. URI: {$uri}"),
        };

        if ($bytes === false) {
            throw new UnsupportedMcpValueException("Resource blob is not valid base64. URI: {$uri}");
        }

        return Upload::fromString($bytes, $name, self::mimeType($resource));
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function image(array $content, array $options): array
    {
        $mimeType = self::mimeType($content);

        if (! in_array($mimeType, self::IMAGE_TYPES, true)) {
            throw new UnsupportedMcpValueException('Unsupported image MIME type: '.($mimeType ?? ''));
        }

        return ['type' => 'image', 'source' => ['type' => 'base64', 'data' => self::string($content, 'data'), 'media_type' => $mimeType], ...$options];
    }

    /**
     * A block from a resource's contents (`uri`, `mimeType`, and its `text` or its base64 `blob`).
     *
     * @param  array<array-key, mixed>  $resource
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function resource(array $resource, array $options): array
    {
        $mimeType = self::mimeType($resource);
        $uri = self::string($resource, 'uri');
        $blob = is_string($resource['blob'] ?? null) ? $resource['blob'] : null;

        if (in_array($mimeType, self::IMAGE_TYPES, true)) {
            return $blob === null
                ? throw new UnsupportedMcpValueException("Image resource must have blob data, not text. URI: {$uri}")
                : ['type' => 'image', 'source' => ['type' => 'base64', 'data' => $blob, 'media_type' => $mimeType], ...$options];
        }

        if ($mimeType === 'application/pdf') {
            return $blob === null
                ? throw new UnsupportedMcpValueException("PDF resource must have blob data, not text. URI: {$uri}")
                : ['type' => 'document', 'source' => ['type' => 'base64', 'data' => $blob, 'media_type' => 'application/pdf'], ...$options];
        }

        if ($mimeType !== null && ! str_starts_with($mimeType, 'text/')) {
            throw new UnsupportedMcpValueException("Unsupported MIME type \"{$mimeType}\" for resource: {$uri}");
        }

        $data = match (true) {
            is_string($resource['text'] ?? null) => $resource['text'],
            $blob !== null => base64_decode($blob, true),
            default => throw new UnsupportedMcpValueException("Unsupported resource contents type. URI: {$uri}"),
        };

        if ($data === false) {
            throw new UnsupportedMcpValueException("Resource blob is not valid base64. URI: {$uri}");
        }

        return ['type' => 'document', 'source' => ['type' => 'text', 'data' => self::utf8($data), 'media_type' => 'text/plain'], ...$options];
    }

    /**
     * Text for the request, which goes out as JSON: bytes that aren't UTF-8 become U+FFFD, as the TypeScript SDK decodes
     * them, where they would fail the next request.
     */
    private static function utf8(string $text): string
    {
        return preg_match('//u', $text) === 1 ? $text : htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    private static function mimeType(array $item): ?string
    {
        return is_string($item['mimeType'] ?? null) ? $item['mimeType'] : null;
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    private static function string(array $item, string $key): string
    {
        return is_string($item[$key] ?? null) ? $item[$key] : '';
    }
}
