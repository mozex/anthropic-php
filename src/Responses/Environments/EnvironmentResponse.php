<?php

declare(strict_types=1);

namespace Anthropic\Responses\Environments;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Environments\Fakeable;

/**
 * An environment: the sandbox a session's agent works in. `config` is the array an update takes back: its `type`
 * (`cloud` or `self_hosted`) and, for a cloud one, its `networking` and its `packages` by package manager. `scope` is
 * `organization` or `account`.
 *
 * @phpstan-type EnvironmentShape array{id: string, type: string, name: string, description?: string|null, config: array{type: string, networking?: array<string, mixed>, packages?: array<string, mixed>}, metadata?: array<string, string>, scope?: string|null, created_at: string, updated_at: string, archived_at?: string|null}
 *
 * @implements ResponseContract<EnvironmentShape>
 */
class EnvironmentResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<EnvironmentShape>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, networking?: array<string, mixed>, packages?: array<string, mixed>}  $config
     * @param  array<string, string>  $metadata
     * @param  EnvironmentShape  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $name,
        public readonly ?string $description,
        public readonly array $config,
        public readonly array $metadata,
        public readonly ?string $scope,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        public readonly ?string $archivedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  EnvironmentShape  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['name'],
            $attributes['description'] ?? null,
            $attributes['config'],
            $attributes['metadata'] ?? [],
            $attributes['scope'] ?? null,
            $attributes['created_at'],
            $attributes['updated_at'],
            $attributes['archived_at'] ?? null,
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
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'config' => $this->config,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->description !== null) {
            $result['description'] = $this->description;
        }

        if ($this->metadata !== []) {
            $result['metadata'] = $this->metadata;
        }

        if ($this->scope !== null) {
            $result['scope'] = $this->scope;
        }

        if ($this->archivedAt !== null) {
            $result['archived_at'] = $this->archivedAt;
        }

        return array_replace($this->attributes, $result);
    }
}
