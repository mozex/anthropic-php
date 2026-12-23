<?php

declare(strict_types=1);

namespace Anthropic\Responses\Messages;

/**
 * Whether the turn can go on where it stopped (Resumable Messages): `available`, with the token that resumes it,
 * `available_on_other_model`, with one a refusal's fallback model takes, or `unavailable`. New types can be added.
 */
class CreateResponseStopDetailsResumption
{
    /**
     * @param  array{type: string, token?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $token,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, token?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['token'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, token?: string|null}
     */
    public function toArray(): array
    {
        $result = [
            'type' => $this->type,
        ];

        if ($this->token !== null) {
            $result['token'] = $this->token;
        }

        return array_replace($this->attributes, $result);
    }
}
