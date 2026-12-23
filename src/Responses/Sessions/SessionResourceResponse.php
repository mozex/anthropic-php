<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Sessions\Fakeable;

/**
 * Something mounted in a session, by `type`: a `file` (`fileId`, the session's own copy), a `github_repository` (`url`,
 * `checkout`) or a `memory_store` (`memoryStoreId`, `access`, `instructions`), which has no `id`. A field another type
 * has is null.
 *
 * @phpstan-type SessionResourceShape array{type: string, id?: string, file_id?: string, memory_store_id?: string, url?: string, checkout?: array{type: string, name?: string, sha?: string}|null, mount_path?: string|null, name?: string|null, description?: string|null, instructions?: string|null, access?: string|null, created_at?: string, updated_at?: string}
 *
 * @implements ResponseContract<SessionResourceShape>
 */
class SessionResourceResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<SessionResourceShape>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, name?: string, sha?: string}|null  $checkout
     * @param  SessionResourceShape  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $id,
        public readonly ?string $fileId,
        public readonly ?string $memoryStoreId,
        public readonly ?string $url,
        public readonly ?array $checkout,
        public readonly ?string $mountPath,
        public readonly ?string $name,
        public readonly ?string $description,
        public readonly ?string $instructions,
        public readonly ?string $access,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  SessionResourceShape  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['id'] ?? null,
            $attributes['file_id'] ?? null,
            $attributes['memory_store_id'] ?? null,
            $attributes['url'] ?? null,
            $attributes['checkout'] ?? null,
            $attributes['mount_path'] ?? null,
            $attributes['name'] ?? null,
            $attributes['description'] ?? null,
            $attributes['instructions'] ?? null,
            $attributes['access'] ?? null,
            $attributes['created_at'] ?? null,
            $attributes['updated_at'] ?? null,
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        $result = [
            'type' => $this->type,
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->id !== null) {
            $result['id'] = $this->id;
        }

        if ($this->fileId !== null) {
            $result['file_id'] = $this->fileId;
        }

        if ($this->memoryStoreId !== null) {
            $result['memory_store_id'] = $this->memoryStoreId;
        }

        if ($this->url !== null) {
            $result['url'] = $this->url;
        }

        if ($this->checkout !== null) {
            $result['checkout'] = $this->checkout;
        }

        if ($this->mountPath !== null) {
            $result['mount_path'] = $this->mountPath;
        }

        if ($this->name !== null) {
            $result['name'] = $this->name;
        }

        if ($this->description !== null) {
            $result['description'] = $this->description;
        }

        if ($this->instructions !== null) {
            $result['instructions'] = $this->instructions;
        }

        if ($this->access !== null) {
            $result['access'] = $this->access;
        }

        if ($this->createdAt !== null) {
            $result['created_at'] = $this->createdAt;
        }

        if ($this->updatedAt !== null) {
            $result['updated_at'] = $this->updatedAt;
        }

        return array_replace($this->attributes, $result);
    }
}
