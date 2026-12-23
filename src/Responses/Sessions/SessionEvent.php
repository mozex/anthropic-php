<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Schema\EmptyObjects;
use ArrayObject;

/**
 * Something that happened in a session, or was sent to it: `type` says what (`user.message`, `agent.message`,
 * `agent.custom_tool_use`, `session.status_idle`, ...), and each other property is null on a type without that field. A
 * type this class doesn't know reads like any other, and `toArray()` has everything the API sent.
 *
 * `processedAt` is null while an event you sent waits its turn. `stopReason` is why the agent went idle (`end_turn`,
 * `requires_action`, `retries_exhausted`, `budget_reached` or `refusal`), read from the object the API sends, whose
 * `event_ids` `callsToAnswer()` gives. `result` is `allow` or `deny` on a `user.tool_confirmation`, the verdict on a
 * `span.outcome_evaluation_end`, and an array saying how it ended on a `workflow_run.status_ended`. `usage` is what the
 * session used so far on a `session.usage`, and an array of one evaluation's tokens on a `span.outcome_evaluation_end`.
 * `agent`, `budget`, `metadata` and `title` on a `session.updated` are what the update changed. `eventId` is the event an
 * `event_start` (whose `event` has its type) or an `event_delta` previews, neither of which has an `id` of its own.
 *
 * @phpstan-import-type SessionAgentShape from SessionAgent
 * @phpstan-import-type SessionBudgetShape from SessionBudget
 * @phpstan-import-type SessionUsageShape from SessionUsage
 *
 * @phpstan-type SessionEventShape array{type: string, id?: string, processed_at?: string|null, session_thread_id?: string|null, content?: array<int, array<string, mixed>>, name?: string, input?: array<string, mixed>|ArrayObject<array-key, mixed>, evaluated_permission?: string, evaluation?: array{type: string, evaluated_permission?: array{type: string, reason_code?: string}}, mcp_server_name?: string, tool_use_id?: string, mcp_tool_use_id?: string, custom_tool_use_id?: string, is_error?: bool|null, result?: string|array{type: string, error?: array{type: string, message: string}}, deny_message?: string|null, stop_reason?: array{type: string, event_ids?: array<int, string>}, stop_details?: array{type: string, category?: string|null, explanation?: string|null}|null, error?: array{type: string, message: string, retry_status?: array{type: string}, mcp_server_name?: string, credential_id?: string, vault_id?: string, repository_url?: string|null, event_id?: string|null, content_index?: int|null}, usage?: SessionUsageShape|array{input_tokens: int, output_tokens: int, cache_creation_input_tokens: int, cache_read_input_tokens: int, speed?: string|null}, budget?: SessionBudgetShape|null, agent?: SessionAgentShape|null, metadata?: array<string, string>, title?: string|null, model_request_start_id?: string, model_usage?: array{input_tokens: int, output_tokens: int, cache_creation_input_tokens: int, cache_read_input_tokens: int, speed?: string|null}, agent_name?: string, from_session_thread_id?: string, from_agent_name?: string|null, to_session_thread_id?: string, to_agent_name?: string|null, outcome_id?: string, description?: string|null, rubric?: array{type: string, file_id?: string, content?: string}, max_iterations?: int|null, iteration?: int, explanation?: string, outcome_evaluation_start_id?: string, workflow_run_id?: string|null, phases?: array<int, array{id: string, name: string, description: string|null}>, workflow_run_phase_id?: string, phase_started_id?: string, event?: array{type: string, id: string}, event_id?: string, delta?: array{type: string, index?: int, content?: array{type: string, text?: string}}}
 *
 * @implements ResponseContract<SessionEventShape>
 */
class SessionEvent implements ResponseContract
{
    /**
     * @use ArrayAccessible<SessionEventShape>
     */
    use ArrayAccessible;

    private const TOOL_CALLS = ['agent.tool_use', 'agent.mcp_tool_use', 'agent.custom_tool_use'];

    /**
     * @param  array<int, array<string, mixed>>|null  $content
     * @param  array<string, mixed>|null  $input
     * @param  array<string, mixed>|null  $evaluation
     * @param  string|array<string, mixed>|null  $result
     * @param  array<string, mixed>|null  $stopDetails
     * @param  array<string, mixed>|null  $error
     * @param  SessionUsage|array<string, mixed>|null  $usage
     * @param  array<string, mixed>|null  $metadata
     * @param  array<string, mixed>|null  $modelUsage
     * @param  array<string, mixed>|null  $rubric
     * @param  array<int, array<string, mixed>>|null  $phases
     * @param  array<string, mixed>|null  $event
     * @param  array<string, mixed>|null  $delta
     * @param  list<string>  $callsToAnswer
     * @param  SessionEventShape  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $id,
        public readonly ?string $processedAt,
        public readonly ?string $sessionThreadId,
        public readonly ?array $content,
        public readonly ?string $name,
        public readonly ?array $input,
        public readonly ?string $evaluatedPermission,
        public readonly ?array $evaluation,
        public readonly ?string $mcpServerName,
        public readonly ?string $toolUseId,
        public readonly ?string $mcpToolUseId,
        public readonly ?string $customToolUseId,
        public readonly ?bool $isError,
        public readonly string|array|null $result,
        public readonly ?string $denyMessage,
        public readonly ?string $stopReason,
        public readonly ?array $stopDetails,
        public readonly ?array $error,
        public readonly SessionUsage|array|null $usage,
        public readonly ?SessionBudget $budget,
        public readonly ?SessionAgent $agent,
        public readonly ?array $metadata,
        public readonly ?string $title,
        public readonly ?string $modelRequestStartId,
        public readonly ?array $modelUsage,
        public readonly ?string $agentName,
        public readonly ?string $fromSessionThreadId,
        public readonly ?string $fromAgentName,
        public readonly ?string $toSessionThreadId,
        public readonly ?string $toAgentName,
        public readonly ?string $outcomeId,
        public readonly ?string $description,
        public readonly ?array $rubric,
        public readonly ?int $maxIterations,
        public readonly ?int $iteration,
        public readonly ?string $explanation,
        public readonly ?string $outcomeEvaluationStartId,
        public readonly ?string $workflowRunId,
        public readonly ?array $phases,
        public readonly ?string $workflowRunPhaseId,
        public readonly ?string $phaseStartedId,
        public readonly ?array $event,
        public readonly ?string $eventId,
        public readonly ?array $delta,
        private readonly array $callsToAnswer,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  SessionEventShape  $attributes
     */
    public static function from(array $attributes): self
    {
        $type = $attributes['type'];
        $input = $attributes['input'] ?? null;
        $result = $attributes['result'] ?? null;
        $usage = self::map($attributes, 'usage');
        $stopReason = self::map($attributes, 'stop_reason') ?? [];
        $event = self::map($attributes, 'event');

        /** @var SessionUsageShape|null $sessionUsage */
        $sessionUsage = $type === 'session.usage' ? $usage : null;

        // the two types whose budget it is
        /** @var SessionBudgetShape|null $budget */
        $budget = in_array($type, ['session.usage', 'session.updated'], true) ? self::map($attributes, 'budget') : null;

        /** @var SessionAgentShape|null $agent */
        $agent = $type === 'session.updated' ? self::map($attributes, 'agent') : null;

        /** @var array<string, mixed>|null $input */
        $input = is_array($input) || $input instanceof ArrayObject ? EmptyObjects::plainValue($input) : null;

        return new self(
            $type,
            self::string($attributes, 'id'),
            self::string($attributes, 'processed_at'),
            self::string($attributes, 'session_thread_id'),
            self::maps($attributes, 'content'),
            self::string($attributes, 'name'),
            // plain arrays here, while toArray() keeps the objects it holds
            $input,
            self::string($attributes, 'evaluated_permission'),
            self::map($attributes, 'evaluation'),
            self::string($attributes, 'mcp_server_name'),
            self::string($attributes, 'tool_use_id'),
            self::string($attributes, 'mcp_tool_use_id'),
            self::string($attributes, 'custom_tool_use_id'),
            is_bool($attributes['is_error'] ?? null) ? $attributes['is_error'] : null,
            is_string($result) ? $result : self::map($attributes, 'result'),
            self::string($attributes, 'deny_message'),
            self::string($stopReason, 'type'),
            self::map($attributes, 'stop_details'),
            self::map($attributes, 'error'),
            $sessionUsage !== null ? SessionUsage::from($sessionUsage) : $usage,
            $budget !== null ? SessionBudget::from($budget) : null,
            $agent !== null ? SessionAgent::from($agent) : null,
            self::map($attributes, 'metadata'),
            self::string($attributes, 'title'),
            self::string($attributes, 'model_request_start_id'),
            self::map($attributes, 'model_usage'),
            self::string($attributes, 'agent_name'),
            self::string($attributes, 'from_session_thread_id'),
            self::string($attributes, 'from_agent_name'),
            self::string($attributes, 'to_session_thread_id'),
            self::string($attributes, 'to_agent_name'),
            self::string($attributes, 'outcome_id'),
            self::string($attributes, 'description'),
            self::map($attributes, 'rubric'),
            self::integer($attributes, 'max_iterations'),
            self::integer($attributes, 'iteration'),
            self::string($attributes, 'explanation'),
            self::string($attributes, 'outcome_evaluation_start_id'),
            self::string($attributes, 'workflow_run_id'),
            self::maps($attributes, 'phases'),
            self::string($attributes, 'workflow_run_phase_id'),
            self::string($attributes, 'phase_started_id'),
            $event,
            self::string($attributes, 'event_id') ?? self::string($event ?? [], 'id'),
            self::map($attributes, 'delta'),
            array_values(array_filter(self::map($stopReason, 'event_ids') ?? [], is_string(...))),
            $attributes,
        );
    }

    /**
     * The event's text: a message's text blocks joined, a tool result's too, or the piece an `event_delta` adds; an
     * empty string when it has none.
     */
    public function text(): string
    {
        $blocks = $this->type === 'event_delta' ? [$this->delta['content'] ?? null] : $this->content ?? [];
        $text = '';

        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return $text;
    }

    /**
     * Whether the agent calls a tool: one of yours (`agent.custom_tool_use`), a built-in one (`agent.tool_use`) or an MCP
     * server's (`agent.mcp_tool_use`).
     */
    public function isToolCall(): bool
    {
        return in_array($this->type, self::TOOL_CALLS, true);
    }

    /**
     * The IDs of the tool calls an agent that went idle with `requires_action` waits for you to answer; none for any
     * other event. A later idle event can list a call again, so run each once.
     *
     * @return list<string>
     */
    public function callsToAnswer(): array
    {
        return $this->callsToAnswer;
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        $result = [];

        if ($this->input !== null) {
            /** @var array<string, mixed>|ArrayObject<array-key, mixed> $input */
            $input = $this->input === [] ? new ArrayObject : EmptyObjects::copy($this->attributes['input'] ?? null);
            $result['input'] = $input;
        }

        if ($this->agent !== null) {
            $result['agent'] = $this->agent->toArray();
        }

        return array_replace($this->attributes, $result);
    }

    /**
     * A field's text, or null for one that isn't there or came some other way: an event of a type newer than this class
     * never ends a stream.
     *
     * @param  array<array-key, mixed>  $attributes
     */
    private static function string(array $attributes, string $key): ?string
    {
        $value = $attributes[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     */
    private static function integer(array $attributes, string $key): ?int
    {
        $value = $attributes[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @return array<string, mixed>|null
     */
    private static function map(array $attributes, string $key): ?array
    {
        $value = $attributes[$key] ?? null;

        /** @var array<string, mixed>|null */
        return is_array($value) ? $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @return array<int, array<string, mixed>>|null
     */
    private static function maps(array $attributes, string $key): ?array
    {
        $value = $attributes[$key] ?? null;

        /** @var array<int, array<string, mixed>>|null */
        return is_array($value) && array_filter($value, is_array(...)) === $value ? $value : null;
    }
}
