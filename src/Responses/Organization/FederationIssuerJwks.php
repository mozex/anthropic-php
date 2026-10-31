<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * How Anthropic finds a federation issuer's signing keys: `type` `discovery` (through the issuer's OIDC discovery
 * document, at `discoveryBase` when it differs from the issuer URL), `explicit_url` (the JWKS endpoint at `url`) or
 * `inline` (the JWK objects in `keys`, never fetched). `caCertPem` is the custom CA a fetch is verified with. Each
 * field another type has is null, and none is added by `toArray()`.
 */
class FederationIssuerJwks
{
    /**
     * @param  array<int, array<string, mixed>>|null  $keys
     * @param  array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $discoveryBase,
        public readonly ?string $url,
        public readonly ?array $keys,
        public readonly ?string $caCertPem,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['discovery_base'] ?? null,
            $attributes['url'] ?? null,
            $attributes['keys'] ?? null,
            $attributes['ca_cert_pem'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, ca_cert_pem?: string|null, discovery_base?: string|null, url?: string, keys?: array<int, array<string, mixed>>}
     */
    public function toArray(): array
    {
        $result = ['type' => $this->type];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->discoveryBase !== null) {
            $result['discovery_base'] = $this->discoveryBase;
        }

        if ($this->url !== null) {
            $result['url'] = $this->url;
        }

        if ($this->keys !== null) {
            $result['keys'] = $this->keys;
        }

        if ($this->caCertPem !== null) {
            $result['ca_cert_pem'] = $this->caCertPem;
        }

        return array_replace($this->attributes, $result);
    }
}
