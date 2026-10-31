<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * One limit of a workspace's rate-limit entry: `type` the limiter (`requests_per_minute`, ...), `value` the limit the
 * workspace gets, `source` where it comes from (a `workspace` override, or the `organization`'s value inherited, when
 * `value` equals `orgLimit`), and `orgLimit` the organization's own value for the same limiter (null when it has none).
 * The organization's limit still applies to a higher override: the lower of the two is enforced.
 */
class WorkspaceRateLimitValue
{
    /**
     * @param  array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly int|float|null $value,
        public readonly int|float|null $orgLimit,
        public readonly ?WorkspaceRateLimitSource $source,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['value'],
            $attributes['org_limit'] ?? null,
            isset($attributes['source']) ? WorkspaceRateLimitSource::from($attributes['source']) : null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, value: int|float|null, org_limit?: int|float|null, source?: array{type: string}}
     */
    public function toArray(): array
    {
        $result = [
            'type' => $this->type,
            'value' => $this->value,
        ];

        // the API always sends it; a fake override may leave it out
        if ($this->source !== null) {
            $result['source'] = $this->source->toArray();
        }

        // only when the API sent it: the null it sends when the organization has no limit stays as it came
        if ($this->orgLimit !== null) {
            $result['org_limit'] = $this->orgLimit;
        }

        return array_replace($this->attributes, $result);
    }
}
