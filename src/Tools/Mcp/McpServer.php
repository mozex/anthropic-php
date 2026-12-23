<?php

declare(strict_types=1);

namespace Anthropic\Tools\Mcp;

use Anthropic\Exceptions\InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * An MCP server Claude calls itself, through the MCP connector (beta): `toArray()` is its `mcp_servers` entry and
 * `toolset()` the `mcp_toolset` entry that goes in `tools`, and the request needs `BETA` in its `betas`, or
 * `BETA_WITH_IMAGES` for the images its tools return. The server must be public, at an `https://` URL. The token is held
 * as a `SensitiveParameterValue`, so no dump or stack trace of the server shows it; a serialized server holds it, so it
 * can ride on a queued job (a subclass that adds state carries it in its own `__serialize()` and `__unserialize()`).
 */
class McpServer
{
    /**
     * The connector's beta, as the docs' examples send it.
     */
    public const BETA = 'mcp-client-2025-11-20';

    /**
     * The connector's beta that also gives Claude, and the reply, the images a tool returns. Send it in place of `BETA`:
     * the API refuses a request with two of the connector's betas, and one that sends such an image back without this one.
     */
    public const BETA_WITH_IMAGES = 'mcp-client-2026-11-21';

    private readonly ?SensitiveParameterValue $token;

    public function __construct(
        public readonly string $url,
        public readonly string $name,
        #[SensitiveParameter] ?string $token = null,
    ) {
        // a blank token, such as an empty environment variable, is none
        $this->token = $token === null || trim($token) === '' ? null : new SensitiveParameterValue($token);

        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new InvalidArgumentException("The MCP connector reaches a server only at an https:// URL: the [{$name}] server's isn't one.");
        }

        if (trim($name) === '') {
            throw new InvalidArgumentException('An MCP server for the connector needs a name, which its toolset names.');
        }
    }

    /**
     * The server's entry for the request's `mcp_servers`.
     *
     * @return array{type: 'url', url: string, name: string, authorization_token?: string}
     */
    public function toArray(): array
    {
        $token = $this->token();

        return [
            'type' => 'url',
            'url' => $this->url,
            'name' => $this->name,
            ...($token === null ? [] : ['authorization_token' => $token]),
        ];
    }

    /**
     * The `mcp_toolset` entry for the request's `tools`, naming this server, with the rest of its configuration as it
     * is (`default_config`, `configs`, `cache_control`).
     *
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    public function toolset(array $configuration = []): array
    {
        foreach (['type', 'mcp_server_name'] as $key) {
            if (array_key_exists($key, $configuration)) {
                throw new InvalidArgumentException("The toolset's {$key} comes from the server, not its configuration.");
            }
        }

        return ['type' => 'mcp_toolset', 'mcp_server_name' => $this->name, ...$configuration];
    }

    /**
     * @return array{url: string, name: string, token: string|null}
     */
    public function __serialize(): array
    {
        return ['url' => $this->url, 'name' => $this->name, 'token' => $this->token()];
    }

    /**
     * @param  array{url: string, name: string, token: string|null}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->url = $data['url'];
        $this->name = $data['name'];
        $this->token = $data['token'] === null ? null : new SensitiveParameterValue($data['token']);
    }

    private function token(): ?string
    {
        $token = $this->token?->getValue();

        return is_string($token) ? $token : null;
    }
}
