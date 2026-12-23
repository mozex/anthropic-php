<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

/**
 * How long a session has run: `activeSeconds` each thread's own running time added up, `durationSeconds` the time since
 * it was created, or until it terminated.
 *
 * @phpstan-type SessionStatsShape array{active_seconds?: int|float|null, duration_seconds?: int|float|null}
 */
class SessionStats
{
    /**
     * @param  SessionStatsShape  $attributes
     */
    private function __construct(
        public readonly int|float|null $activeSeconds,
        public readonly int|float|null $durationSeconds,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  SessionStatsShape  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['active_seconds'] ?? null,
            $attributes['duration_seconds'] ?? null,
            $attributes,
        );
    }

    /**
     * @return SessionStatsShape
     */
    public function toArray(): array
    {
        $result = [];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->activeSeconds !== null) {
            $result['active_seconds'] = $this->activeSeconds;
        }

        if ($this->durationSeconds !== null) {
            $result['duration_seconds'] = $this->durationSeconds;
        }

        return array_replace($this->attributes, $result);
    }
}
