<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

/**
 * How many web searches and fetches a session made; fetches aren't metered, so theirs reads 0.
 *
 * @phpstan-type SessionUsageServerToolUseShape array{web_fetch_requests?: int|null, web_search_requests?: int|null}
 */
class SessionUsageServerToolUse
{
    /**
     * @param  SessionUsageServerToolUseShape  $attributes
     */
    private function __construct(
        public readonly ?int $webFetchRequests,
        public readonly ?int $webSearchRequests,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  SessionUsageServerToolUseShape  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['web_fetch_requests'] ?? null,
            $attributes['web_search_requests'] ?? null,
            $attributes,
        );
    }

    /**
     * @return SessionUsageServerToolUseShape
     */
    public function toArray(): array
    {
        $result = [];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->webFetchRequests !== null) {
            $result['web_fetch_requests'] = $this->webFetchRequests;
        }

        if ($this->webSearchRequests !== null) {
            $result['web_search_requests'] = $this->webSearchRequests;
        }

        return array_replace($this->attributes, $result);
    }
}
