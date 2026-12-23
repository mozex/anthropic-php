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
 * A session: an agent at work in an environment. `status` is `idle` (it waits for input), `running`, `rescheduling` (a
 * passing error, tried again) or `terminated`; `asyncTools` is `enabled` or `disabled`, read from the `{type}` object
 * the API answers with.
 *
 * @phpstan-type SessionShape array{id: string, type: string, status: string, title?: string|null, agent: array{id: string, type: string, name: string, version: int, description?: string|null, model: array{id: string, effort?: array{type: string}|null, inference_geo?: string|null, speed?: string|null}, system?: string|null, tools?: array<int, array<string, mixed>>, mcp_servers?: array<int, array{type: string, name: string, url: string}>, skills?: array<int, array{type: string, skill_id: string, version: string}>, multiagent?: array<string, mixed>|null, execution_identity?: array{type: string, role_arn?: string}|null}, environment_id: string, async_tools?: array{type: string}|null, budget?: array{type: string, max_list_cost: array{amount: string, currency: string}}|null, usage?: array{input_tokens?: int|null, output_tokens?: int|null, cache_read_input_tokens?: int|null, cache_creation?: array{ephemeral_1h_input_tokens?: int|null, ephemeral_5m_input_tokens?: int|null}|null, server_tool_use?: array{web_fetch_requests?: int|null, web_search_requests?: int|null}|null, active_seconds?: int|float|null, list_cost?: array{amount: string, currency: string}|null}|null, stats?: array{active_seconds?: int|float|null, duration_seconds?: int|float|null}|null, outcome_evaluations?: array<int, array{type: string, outcome_id: string, description: string, iteration: int, result: string, explanation?: string|null, completed_at?: string|null}>, resources?: array<int, array{type: string, id?: string, file_id?: string, memory_store_id?: string, url?: string, checkout?: array{type: string, name?: string, sha?: string}|null, mount_path?: string|null, name?: string|null, description?: string|null, instructions?: string|null, access?: string|null, created_at?: string, updated_at?: string}>, vault_ids?: array<int, string>, metadata?: array<string, string>, deployment_id?: string|null, created_at: string, updated_at: string, archived_at?: string|null}
 *
 * @implements ResponseContract<SessionShape>
 */
class SessionResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<SessionShape>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, SessionOutcomeEvaluation>  $outcomeEvaluations
     * @param  array<int, SessionResourceResponse>  $resources
     * @param  array<int, string>  $vaultIds
     * @param  array<string, string>  $metadata
     * @param  SessionShape  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $status,
        public readonly ?string $title,
        public readonly SessionAgent $agent,
        public readonly string $environmentId,
        public readonly ?string $asyncTools,
        public readonly ?SessionBudget $budget,
        public readonly ?SessionUsage $usage,
        public readonly ?SessionStats $stats,
        public readonly array $outcomeEvaluations,
        public readonly array $resources,
        public readonly array $vaultIds,
        public readonly array $metadata,
        public readonly ?string $deploymentId,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        public readonly ?string $archivedAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  SessionShape  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['status'],
            $attributes['title'] ?? null,
            SessionAgent::from($attributes['agent']),
            $attributes['environment_id'],
            $attributes['async_tools']['type'] ?? null,
            isset($attributes['budget']) ? SessionBudget::from($attributes['budget']) : null,
            isset($attributes['usage']) ? SessionUsage::from($attributes['usage']) : null,
            isset($attributes['stats']) ? SessionStats::from($attributes['stats']) : null,
            array_map(SessionOutcomeEvaluation::from(...), $attributes['outcome_evaluations'] ?? []),
            array_map(fn (array $item): SessionResourceResponse => SessionResourceResponse::from($item, $meta), $attributes['resources'] ?? []),
            $attributes['vault_ids'] ?? [],
            $attributes['metadata'] ?? [],
            $attributes['deployment_id'] ?? null,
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
            'status' => $this->status,
            'agent' => $this->agent->toArray(),
            'environment_id' => $this->environmentId,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->title !== null) {
            $result['title'] = $this->title;
        }

        if ($this->budget !== null) {
            $result['budget'] = $this->budget->toArray();
        }

        if ($this->usage !== null) {
            $result['usage'] = $this->usage->toArray();
        }

        if ($this->stats !== null) {
            $result['stats'] = $this->stats->toArray();
        }

        if ($this->outcomeEvaluations !== []) {
            $result['outcome_evaluations'] = array_map(static fn (SessionOutcomeEvaluation $item): array => $item->toArray(), $this->outcomeEvaluations);
        }

        if ($this->resources !== []) {
            $result['resources'] = array_map(static fn (SessionResourceResponse $item): array => $item->toArray(), $this->resources);
        }

        if ($this->vaultIds !== []) {
            $result['vault_ids'] = $this->vaultIds;
        }

        if ($this->metadata !== []) {
            $result['metadata'] = $this->metadata;
        }

        if ($this->deploymentId !== null) {
            $result['deployment_id'] = $this->deploymentId;
        }

        if ($this->archivedAt !== null) {
            $result['archived_at'] = $this->archivedAt;
        }

        return array_replace($this->attributes, $result);
    }
}
