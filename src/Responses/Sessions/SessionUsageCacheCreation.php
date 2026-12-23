<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

/**
 * The tokens a session wrote to the prompt cache, by how long they're kept.
 *
 * @phpstan-type SessionUsageCacheCreationShape array{ephemeral_1h_input_tokens?: int|null, ephemeral_5m_input_tokens?: int|null}
 */
class SessionUsageCacheCreation
{
    /**
     * @param  SessionUsageCacheCreationShape  $attributes
     */
    private function __construct(
        public readonly ?int $ephemeral1hInputTokens,
        public readonly ?int $ephemeral5mInputTokens,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  SessionUsageCacheCreationShape  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['ephemeral_1h_input_tokens'] ?? null,
            $attributes['ephemeral_5m_input_tokens'] ?? null,
            $attributes,
        );
    }

    /**
     * @return SessionUsageCacheCreationShape
     */
    public function toArray(): array
    {
        $result = [];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->ephemeral1hInputTokens !== null) {
            $result['ephemeral_1h_input_tokens'] = $this->ephemeral1hInputTokens;
        }

        if ($this->ephemeral5mInputTokens !== null) {
            $result['ephemeral_5m_input_tokens'] = $this->ephemeral5mInputTokens;
        }

        return array_replace($this->attributes, $result);
    }
}
