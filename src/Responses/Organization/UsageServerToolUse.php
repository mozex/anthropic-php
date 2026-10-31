<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The server tools' use: `webSearchRequests` the web searches made.
 */
class UsageServerToolUse
{
    /**
     * @param  array{web_search_requests: int}  $attributes
     */
    private function __construct(
        public readonly int $webSearchRequests,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{web_search_requests: int}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['web_search_requests'],
            $attributes,
        );
    }

    /**
     * @return array{web_search_requests: int}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'web_search_requests' => $this->webSearchRequests,
        ]);
    }
}
