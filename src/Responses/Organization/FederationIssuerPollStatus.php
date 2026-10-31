<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * Where Anthropic's polling of a federation issuer's signing keys stands: `consecutiveFailures` the fetches that
 * failed since the last success, `lastFetchedAt` when the last one succeeded and `nextPollAt` when the next one runs
 * (null while polling is paused). Both times are null until there's one, and re-serialized only when not null.
 */
class FederationIssuerPollStatus
{
    /**
     * @param  array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}  $attributes
     */
    private function __construct(
        public readonly int|float $consecutiveFailures,
        public readonly ?string $lastFetchedAt,
        public readonly ?string $nextPollAt,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['consecutive_failures'],
            $attributes['last_fetched_at'] ?? null,
            $attributes['next_poll_at'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{consecutive_failures: int|float, last_fetched_at?: string|null, next_poll_at?: string|null}
     */
    public function toArray(): array
    {
        $result = ['consecutive_failures' => $this->consecutiveFailures];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->lastFetchedAt !== null) {
            $result['last_fetched_at'] = $this->lastFetchedAt;
        }

        if ($this->nextPollAt !== null) {
            $result['next_poll_at'] = $this->nextPollAt;
        }

        return array_replace($this->attributes, $result);
    }
}
