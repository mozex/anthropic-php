<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * The conditions a verified token has to meet for a federation rule to apply, every one that's set: `subjectPrefix`
 * the `sub` claim (exact, or a prefix when it ends in `*`), `claims` exact string pairs against top-level claims,
 * `condition` a CEL expression over `claims`, and `audience` the `aud` claim in place of Anthropic's expected one.
 * Each is null when it isn't set, and re-serialized only when not null.
 */
class FederationRuleMatch
{
    /**
     * @param  array<string, string>|null  $claims
     * @param  array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}  $attributes
     */
    private function __construct(
        public readonly ?string $subjectPrefix,
        public readonly ?array $claims,
        public readonly ?string $condition,
        public readonly ?string $audience,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['subject_prefix'] ?? null,
            $attributes['claims'] ?? null,
            $attributes['condition'] ?? null,
            $attributes['audience'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{audience?: string|null, claims?: array<string, string>|null, condition?: string|null, subject_prefix?: string|null}
     */
    public function toArray(): array
    {
        $result = [];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->subjectPrefix !== null) {
            $result['subject_prefix'] = $this->subjectPrefix;
        }

        if ($this->claims !== null) {
            $result['claims'] = $this->claims;
        }

        if ($this->condition !== null) {
            $result['condition'] = $this->condition;
        }

        if ($this->audience !== null) {
            $result['audience'] = $this->audience;
        }

        return array_replace($this->attributes, $result);
    }
}
