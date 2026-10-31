<?php

declare(strict_types=1);

namespace Anthropic\Responses\Skills;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Skills\Fakeable;

/**
 * @implements ResponseContract<array{data: array<int, array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}>, next_page: ?string}>
 */
class SkillListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}>, next_page: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, SkillResponse>  $data
     * @param  array{data: array<int, array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}>, next_page: ?string}  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $nextPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{data: array<int, array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}>, next_page: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $result): SkillResponse => SkillResponse::from($result, $meta), $attributes['data']),
            $attributes['next_page'],
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'data' => array_map(static fn (SkillResponse $response): array => $response->toArray(), $this->data),
            'next_page' => $this->nextPage,
        ]);
    }
}
