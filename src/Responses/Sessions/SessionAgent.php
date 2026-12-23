<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

use Anthropic\Responses\Agents\AgentModel;
use Anthropic\Schema\EmptyObjects;

/**
 * The agent as a session runs it: the version it was created with, its overrides applied and the session's own updates
 * to `tools` and `mcpServers`, the two arrays a session's update takes back whole.
 *
 * @phpstan-type SessionAgentShape array{id: string, type: string, name: string, version: int, description?: string|null, model: array{id: string, effort?: array{type: string}|null, inference_geo?: string|null, speed?: string|null}, system?: string|null, tools?: array<int, array<string, mixed>>, mcp_servers?: array<int, array{type: string, name: string, url: string}>, skills?: array<int, array{type: string, skill_id: string, version: string}>, multiagent?: array<string, mixed>|null, execution_identity?: array{type: string, role_arn?: string}|null}
 */
class SessionAgent
{
    /**
     * @param  array<int, array<string, mixed>>  $tools
     * @param  array<int, array{type: string, name: string, url: string}>  $mcpServers
     * @param  array<int, array{type: string, skill_id: string, version: string}>  $skills
     * @param  array<string, mixed>|null  $multiagent
     * @param  array{type: string, role_arn?: string}|null  $executionIdentity
     * @param  SessionAgentShape  $attributes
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
        protected readonly array $attributes,
    ) {}

    /**
     * @param  SessionAgentShape  $attributes
     */
    public static function from(array $attributes): self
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
            isset($attributes['multiagent']) ? EmptyObjects::plain($attributes['multiagent']) : null,
            $attributes['execution_identity'] ?? null,
            $attributes,
        );
    }

    /**
     * @return SessionAgentShape
     */
    public function toArray(): array
    {
        $result = [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'version' => $this->version,
            'model' => $this->model->toArray(),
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
            $result['multiagent'] = self::withTools($this->multiagent);
        }

        if ($this->executionIdentity !== null) {
            $result['execution_identity'] = $this->executionIdentity;
        }

        return array_replace($this->attributes, $result);
    }

    /**
     * What an agent can hand work to, with `{}` back in the tools of every agent it lists, at whichever level.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $multiagent
     * @return array<TKey, mixed>
     */
    private static function withTools(array $multiagent): array
    {
        foreach ($multiagent as $key => $value) {
            if (is_array($value)) {
                $multiagent[$key] = $key === 'tools' ? array_map(EmptyObjects::anyDefinition(...), $value) : self::withTools($value);
            }
        }

        return $multiagent;
    }
}
