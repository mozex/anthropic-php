<?php

declare(strict_types=1);

namespace Anthropic\Responses\Files;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Files\Fakeable;

/**
 * @implements ResponseContract<array{data: array<int, array{id: string, type: string, filename: string, mime_type: string, size_bytes: int, created_at: string, downloadable?: bool, expires_at?: string|null, scope?: array{id: string, type: string}}>, first_id: ?string, last_id: ?string, has_more: bool, next_page?: ?string}>
 */
class FileListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{data: array<int, array{id: string, type: string, filename: string, mime_type: string, size_bytes: int, created_at: string, downloadable?: bool, expires_at?: string|null, scope?: array{id: string, type: string}}>, first_id: ?string, last_id: ?string, has_more: bool, next_page?: ?string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, FileResponse>  $data
     * @param  array{data: array<int, array{id: string, type: string, filename: string, mime_type: string, size_bytes: int, created_at: string, downloadable?: bool, expires_at?: string|null, scope?: array{id: string, type: string}}>, first_id?: ?string, last_id?: ?string, has_more?: bool, next_page?: ?string}  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $firstId,
        public readonly ?string $lastId,
        public readonly bool $hasMore,
        public readonly ?string $nextPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{data: array<int, array{id: string, type: string, filename: string, mime_type: string, size_bytes: int, created_at: string, downloadable?: bool, expires_at?: string|null, scope?: array{id: string, type: string}}>, first_id?: ?string, last_id?: ?string, has_more?: bool, next_page?: ?string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        $data = array_map(
            fn (array $result): FileResponse => FileResponse::from($result, $meta),
            $attributes['data'],
        );

        // a GA page has no first_id, last_id or has_more: each one missing comes from its files or its next_page
        $ids = array_column($attributes['data'], 'id');
        $nextPage = $attributes['next_page'] ?? null;

        return new self(
            $data,
            array_key_exists('first_id', $attributes) ? $attributes['first_id'] : ($ids[0] ?? null),
            array_key_exists('last_id', $attributes) ? $attributes['last_id'] : ($ids[count($ids) - 1] ?? null),
            $attributes['has_more'] ?? ($nextPage !== null),
            $nextPage,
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
            'data' => array_map(
                static fn (FileResponse $response): array => $response->toArray(),
                $this->data,
            ),
            'first_id' => $this->firstId,
            'last_id' => $this->lastId,
            'has_more' => $this->hasMore,
            ...(array_key_exists('next_page', $this->attributes) ? ['next_page' => $this->nextPage] : []),
        ]);
    }
}
