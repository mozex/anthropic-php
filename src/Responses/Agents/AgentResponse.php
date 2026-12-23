<?php

declare(strict_types=1);

namespace Anthropic\Responses\Agents;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Schema\EmptyObjects;
use Anthropic\Testing\Responses\Concerns\Agents\Fakeable;

/**
 * An agent: a versioned configuration sessions run, `version` going up with each update that changes it. `tools`,
 * `mcpServers`, `skills`, `multiagent` and `executionIdentity` are arrays in the shape an update takes. A list replaces
 * the stored one, so change it and send it whole (a custom tool sent without its `permission_policy` goes back to
 * `always_allow`); a `multiagent_20261001` block merges into the stored one instead.
 *
 * @phpstan-type AgentShape array{id: string, type: string, name: string, version: int, description?: string|null, model: array{id: string, effort?: array{type: string}|null, inference_geo?: string|null, speed?: string|null}, system?: string|null, tools?: array<int, array<string, mixed>>, mcp_servers?: array<int, array{type: string, name: string, url: string}>, skills?: array<int, array{type: string, skill_id: string, version: string}>, multiagent?: array<string, mixed>|null, execution_identity?: array{type: string, role_arn?: string}|null, metadata?: array<string, string>, created_at: string, updated_at: string, archived_at?: string|null}
 *
 * @implements ResponseContract<AgentShape>
 */
class AgentResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<AgentShape>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, array<string, mixed>>  $tools
     * @param  array<int, array{type: string, name: string, url: string}>  $mcpServers
     * @param  array<int, array{type: string, skill_id: string, version: string}>  $skills
     * @param  array<string, mixed>|null  $multiagent
     * @param  array{type: string, role_arn?: string}|null  $executionIdentity
     * @param  array<string, string>  $metadata
     * @param  AgentShape  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $name,
        public readonly int $version,
        public readonly ?string $description,
        public readonly AgentModel $model,
        public readonly ?string $system,
        public readonly array $tools,
        public readonly array $mcpServers,
        public readonly array $skills,
        public readonly ?array $multiagent,
        public readonly ?array $executionIdentity,
        public readonly array $metadata,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        public readonly ?string $archivedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  AgentShape  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['name'],
            $attributes['version'],
            $attributes['description'] ?? null,
            AgentModel::from($attributes['model']),
            $attributes['system'] ?? null,
            array_map(EmptyObjects::plain(...), $attributes['tools'] ?? []),
            $attributes['mcp_servers'] ?? [],
            $attributes['skills'] ?? [],
            $attributes['multiagent'] ?? null,
            $attributes['execution_identity'] ?? null,
            $attributes['metadata'] ?? [],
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
            'version' => $this->version,
            'model' => $this->model->toArray(),
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->description !== null) {
            $result['description'] = $this->description;
        }

        if ($this->system !== null) {
            $result['system'] = $this->system;
        }

        if ($this->tools !== []) {
            $result['tools'] = array_map(EmptyObjects::definition(...), $this->tools);
        }

        if ($this->mcpServers !== []) {
            $result['mcp_servers'] = $this->mcpServers;
        }

        if ($this->skills !== []) {
            $result['skills'] = $this->skills;
        }

        if ($this->multiagent !== null) {
            $result['multiagent'] = $this->multiagent;
        }

        if ($this->executionIdentity !== null) {
            $result['execution_identity'] = $this->executionIdentity;
        }

        if ($this->metadata !== []) {
            $result['metadata'] = $this->metadata;
        }

        if ($this->archivedAt !== null) {
            $result['archived_at'] = $this->archivedAt;
        }

        return array_replace($this->attributes, $result);
    }
}
