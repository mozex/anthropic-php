<?php

declare(strict_types=1);

namespace Anthropic\Responses\Messages;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Exceptions\StructuredOutputException;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Schema\Schema;
use Anthropic\Testing\Responses\Concerns\Messages\Fakeable;
use ArrayObject;

/**
 * @implements ResponseContract<array{id: string, type: string, role: string, model: string, stop_sequence: string|null, usage: array{input_tokens: int, output_tokens: int, cache_creation_input_tokens: int, cache_read_input_tokens: int, cache_creation?: array{ephemeral_5m_input_tokens: int, ephemeral_1h_input_tokens: int}|null, service_tier?: string|null, server_tool_use?: array<string, int>|null, inference_geo?: string|null, output_tokens_details?: array{thinking_tokens?: int}|null, speed?: string|null, iterations?: array<int, array{type: string, model?: string|null, input_tokens: int, output_tokens: int, cache_read_input_tokens?: int, cache_creation_input_tokens?: int, cache_creation?: array{ephemeral_5m_input_tokens: int, ephemeral_1h_input_tokens: int}|null}>|null, fallback_credit?: array{status: array{type: string, reason?: string, remove_to_redeem?: array<int, string>|null}}|null}, content: array<int, array{type: string, text?: string|null, id?: string|null, name?: string|null, input?: array<string, mixed>|ArrayObject<string, mixed>|null, thinking?: string|null, signature?: string|null, data?: string|null, tool_use_id?: string|null, content?: array<int|string, mixed>|string|null, citations?: array<int|string, mixed>|null, caller?: array{type: string, tool_id?: string|null}|null, file_id?: string|null, from?: array{model: string}|null, to?: array{model: string}|null, toolset_name?: string|null, server_name?: string|null, is_error?: bool|null, encrypted_content?: string|null, tool_changes?: array<int, array{type: string, tool: array<string, mixed>}>|null, mcp_server_name?: string|null, tools?: array<int, array{name: string, description?: string|null, input_schema: array<string, mixed>}>|null, trigger?: array{type: string, category?: string|null}|null}>, stop_reason: string|null, stop_details?: array{type: string, category?: string|null, explanation?: string|null, recommended_model?: string|null, fallback_credit_token?: string|null, fallback_has_prefill_claim?: bool|null, resumption?: array{type: string, token?: string|null}|null}|null, container?: array{id: string, expires_at: string, skills?: array<int, array{type: string, skill_id: string, version: string}>|null}|null, context_management?: array{applied_edits: array<int, array<string, mixed>>}|null, diagnostics?: array{cache_miss_reason?: array{type: string, cache_missed_input_tokens?: int|null}|null}|null, input_transformations?: array<int, array{type: string, path: string, reason: string}>|null, incomplete_content?: array<int, array{type: string, text?: string|null, thinking?: string|null, citations?: array<int|string, mixed>|null, partial_json?: string|null, tool_use_id?: string|null, name?: string|null, toolset_name?: string|null, server_name?: string|null, caller?: array{type: string, tool_id?: string|null}|null}>|null}>
 */
class CreateResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, role: string, model: string, stop_sequence: string|null, usage: array{input_tokens: int, output_tokens: int, cache_creation_input_tokens: int, cache_read_input_tokens: int, cache_creation?: array{ephemeral_5m_input_tokens: int, ephemeral_1h_input_tokens: int}|null, service_tier?: string|null, server_tool_use?: array<string, int>|null, inference_geo?: string|null, output_tokens_details?: array{thinking_tokens?: int}|null, speed?: string|null, iterations?: array<int, array{type: string, model?: string|null, input_tokens: int, output_tokens: int, cache_read_input_tokens?: int, cache_creation_input_tokens?: int, cache_creation?: array{ephemeral_5m_input_tokens: int, ephemeral_1h_input_tokens: int}|null}>|null, fallback_credit?: array{status: array{type: string, reason?: string, remove_to_redeem?: array<int, string>|null}}|null}, content: array<int, array{type: string, text?: string|null, id?: string|null, name?: string|null, input?: array<string, mixed>|ArrayObject<string, mixed>|null, thinking?: string|null, signature?: string|null, data?: string|null, tool_use_id?: string|null, content?: array<int|string, mixed>|string|null, citations?: array<int|string, mixed>|null, caller?: array{type: string, tool_id?: string|null}|null, file_id?: string|null, from?: array{model: string}|null, to?: array{model: string}|null, toolset_name?: string|null, server_name?: string|null, is_error?: bool|null, encrypted_content?: string|null, tool_changes?: array<int, array{type: string, tool: array<string, mixed>}>|null, mcp_server_name?: string|null, tools?: array<int, array{name: string, description?: string|null, input_schema: array<string, mixed>}>|null, trigger?: array{type: string, category?: string|null}|null}>, stop_reason: string|null, stop_details?: array{type: string, category?: string|null, explanation?: string|null, recommended_model?: string|null, fallback_credit_token?: string|null, fallback_has_prefill_claim?: bool|null, resumption?: array{type: string, token?: string|null}|null}|null, container?: array{id: string, expires_at: string, skills?: array<int, array{type: string, skill_id: string, version: string}>|null}|null, context_management?: array{applied_edits: array<int, array<string, mixed>>}|null, diagnostics?: array{cache_miss_reason?: array{type: string, cache_missed_input_tokens?: int|null}|null}|null, input_transformations?: array<int, array{type: string, path: string, reason: string}>|null, incomplete_content?: array<int, array{type: string, text?: string|null, thinking?: string|null, citations?: array<int|string, mixed>|null, partial_json?: string|null, tool_use_id?: string|null, name?: string|null, toolset_name?: string|null, server_name?: string|null, caller?: array{type: string, tool_id?: string|null}|null}>|null}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, CreateResponseContent>  $content
     * @param  array<int, CreateResponseIncompleteContent>|null  $incomplete_content
     * @param  array{id: string, expires_at: string, skills?: array<int, array{type: string, skill_id: string, version: string}>|null}|null  $container
     * @param  array{applied_edits: array<int, array<string, mixed>>}|null  $context_management
     * @param  array<int, array{type: string, path: string, reason: string}>|null  $input_transformations
     * @param  array{id: string, type: string, role: string, model: string, stop_sequence?: string|null, usage: array{input_tokens: int, output_tokens: int, cache_creation_input_tokens?: int|null, cache_read_input_tokens?: int|null, cache_creation?: array{ephemeral_5m_input_tokens: int, ephemeral_1h_input_tokens: int}|null, service_tier?: string|null, server_tool_use?: array{web_search_requests?: int, web_fetch_requests?: int, code_execution_requests?: int, tool_search_requests?: int}|null, inference_geo?: string|null, output_tokens_details?: array{thinking_tokens?: int}|null, speed?: string|null, iterations?: array<int, array{type: string, model?: string|null, input_tokens: int, output_tokens: int, cache_read_input_tokens?: int, cache_creation_input_tokens?: int, cache_creation?: array{ephemeral_5m_input_tokens: int, ephemeral_1h_input_tokens: int}|null}>|null, fallback_credit?: array{status: array{type: string, reason?: string, remove_to_redeem?: array<int, string>|null}}|null}, content: array<int, array{type: string, text?: string|null, id?: string|null, name?: string|null, input?: array<string, mixed>|ArrayObject<string, mixed>|null, thinking?: string|null, signature?: string|null, data?: string|null, tool_use_id?: string|null, content?: array<int|string, mixed>|string|null, citations?: array<int|string, mixed>|null, caller?: array{type: string, tool_id?: string|null}|null, file_id?: string|null, from?: array{model: string}|null, to?: array{model: string}|null, toolset_name?: string|null, server_name?: string|null, is_error?: bool|null, encrypted_content?: string|null, tool_changes?: array<int, array{type: string, tool: array<string, mixed>}>|null, mcp_server_name?: string|null, tools?: array<int, array{name: string, description?: string|null, input_schema: array<string, mixed>}>|null, trigger?: array{type: string, category?: string|null}|null}>, stop_reason: string|null, stop_details?: array{type: string, category?: string|null, explanation?: string|null, recommended_model?: string|null, fallback_credit_token?: string|null, fallback_has_prefill_claim?: bool|null, resumption?: array{type: string, token?: string|null}|null}|null, container?: array{id: string, expires_at: string, skills?: array<int, array{type: string, skill_id: string, version: string}>|null}|null, context_management?: array{applied_edits: array<int, array<string, mixed>>}|null, diagnostics?: array{cache_miss_reason?: array{type: string, cache_missed_input_tokens?: int|null}|null}|null, input_transformations?: array<int, array{type: string, path: string, reason: string}>|null, incomplete_content?: array<int, array{type: string, text?: string|null, thinking?: string|null, citations?: array<int|string, mixed>|null, partial_json?: string|null, tool_use_id?: string|null, name?: string|null, toolset_name?: string|null, server_name?: string|null, caller?: array{type: string, tool_id?: string|null}|null}>|null}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $role,
        public readonly string $model,
        public readonly ?string $stop_sequence,
        public readonly ?string $stop_reason,
        public readonly ?CreateResponseStopDetails $stop_details,
        public readonly array $content,
        public readonly CreateResponseUsage $usage,
        public readonly ?array $container,
        public readonly ?array $context_management,
        public readonly ?CreateResponseDiagnostics $diagnostics,
        private readonly MetaInformation $meta,
        public readonly ?array $input_transformations,
        public readonly ?array $incomplete_content,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, role: string, model: string, stop_sequence?: string|null, usage: array{input_tokens: int, output_tokens: int, cache_creation_input_tokens?: int|null, cache_read_input_tokens?: int|null, cache_creation?: array{ephemeral_5m_input_tokens: int, ephemeral_1h_input_tokens: int}|null, service_tier?: string|null, server_tool_use?: array{web_search_requests?: int, web_fetch_requests?: int, code_execution_requests?: int, tool_search_requests?: int}|null, inference_geo?: string|null, output_tokens_details?: array{thinking_tokens?: int}|null, speed?: string|null, iterations?: array<int, array{type: string, model?: string|null, input_tokens: int, output_tokens: int, cache_read_input_tokens?: int, cache_creation_input_tokens?: int, cache_creation?: array{ephemeral_5m_input_tokens: int, ephemeral_1h_input_tokens: int}|null}>|null, fallback_credit?: array{status: array{type: string, reason?: string, remove_to_redeem?: array<int, string>|null}}|null}, content: array<int, array{type: string, text?: string|null, id?: string|null, name?: string|null, input?: array<string, mixed>|ArrayObject<string, mixed>|null, thinking?: string|null, signature?: string|null, data?: string|null, tool_use_id?: string|null, content?: array<int|string, mixed>|string|null, citations?: array<int|string, mixed>|null, caller?: array{type: string, tool_id?: string|null}|null, file_id?: string|null, from?: array{model: string}|null, to?: array{model: string}|null, toolset_name?: string|null, server_name?: string|null, is_error?: bool|null, encrypted_content?: string|null, tool_changes?: array<int, array{type: string, tool: array<string, mixed>}>|null, mcp_server_name?: string|null, tools?: array<int, array{name: string, description?: string|null, input_schema: array<string, mixed>}>|null, trigger?: array{type: string, category?: string|null}|null}>, stop_reason: string|null, stop_details?: array{type: string, category?: string|null, explanation?: string|null, recommended_model?: string|null, fallback_credit_token?: string|null, fallback_has_prefill_claim?: bool|null, resumption?: array{type: string, token?: string|null}|null}|null, container?: array{id: string, expires_at: string, skills?: array<int, array{type: string, skill_id: string, version: string}>|null}|null, context_management?: array{applied_edits: array<int, array<string, mixed>>}|null, diagnostics?: array{cache_miss_reason?: array{type: string, cache_missed_input_tokens?: int|null}|null}|null, input_transformations?: array<int, array{type: string, path: string, reason: string}>|null, incomplete_content?: array<int, array{type: string, text?: string|null, thinking?: string|null, citations?: array<int|string, mixed>|null, partial_json?: string|null, tool_use_id?: string|null, name?: string|null, toolset_name?: string|null, server_name?: string|null, caller?: array{type: string, tool_id?: string|null}|null}>|null}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        $content = array_map(fn (array $result): CreateResponseContent => CreateResponseContent::from(
            $result
        ), $attributes['content']);

        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['role'],
            $attributes['model'],
            $attributes['stop_sequence'] ?? null,
            $attributes['stop_reason'],
            isset($attributes['stop_details']) ? CreateResponseStopDetails::from($attributes['stop_details']) : null,
            $content,
            CreateResponseUsage::from($attributes['usage']),
            $attributes['container'] ?? null,
            $attributes['context_management'] ?? null,
            isset($attributes['diagnostics']) ? CreateResponseDiagnostics::from($attributes['diagnostics']) : null,
            $meta,
            $attributes['input_transformations'] ?? null,
            isset($attributes['incomplete_content']) ? array_map(fn (array $block): CreateResponseIncompleteContent => CreateResponseIncompleteContent::from($block), $attributes['incomplete_content']) : null,
            $attributes,
        );
    }

    /**
     * Returns the message as the API sent it, with the known fields re-serialized, so its content can be sent back unchanged.
     *
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        $result = [
            'id' => $this->id,
            'type' => $this->type,
            'role' => $this->role,
            'model' => $this->model,
            'stop_sequence' => $this->stop_sequence,
            'usage' => $this->usage->toArray(),
            'content' => array_map(
                static fn (CreateResponseContent $result): array => $result->toArray(),
                $this->content,
            ),
            'stop_reason' => $this->stop_reason,
        ];

        if ($this->stop_details !== null) {
            $result['stop_details'] = $this->stop_details->toArray();
        }

        if ($this->diagnostics !== null) {
            $result['diagnostics'] = $this->diagnostics->toArray();
        }

        if ($this->incomplete_content !== null) {
            $result['incomplete_content'] = array_map(static fn (CreateResponseIncompleteContent $block): array => $block->toArray(), $this->incomplete_content);
        }

        return array_replace($this->attributes, $result);
    }

    /**
     * The token that resumes this turn where it stopped (Resumable Messages): sent as `resumption: {type: enabled,
     * token}` with the same request and this reply's content as the last assistant message. Null when the turn is over,
     * or stopped where the API can't resume it. A refusal's token, which only another model can use, isn't this one:
     * it's in `$stop_details->resumption`.
     */
    public function resumptionToken(): ?string
    {
        $resumption = $this->stop_details?->resumption;

        return $resumption?->type === 'available' ? $resumption->token : null;
    }

    /**
     * The structured output in the reply, checked against the schema as written: a class built from it, or with a
     * schema array the decoded value, its `enum` and `const` strings in their declared case. It reads the last text
     * block, where JSON output goes. Pass the class or the schema as written: a `Schema::format()` is unwrapped, but
     * its schema is the sanitized one, whose moved constraints are only descriptions.
     *
     * @template T of object
     *
     * @param  class-string<T>|array<array-key, mixed>  $schema
     * @return ($schema is class-string<T> ? T : mixed)
     *
     * @throws StructuredOutputException when Claude refused, ran out of tokens, hasn't finished or never matched the
     *                                   schema, or the reply isn't the schema's
     */
    public function parse(string|array $schema): mixed
    {
        $exception = match ($this->stop_reason) {
            'refusal' => StructuredOutputException::refused(),
            'schema_enforcement_failed' => StructuredOutputException::schemaEnforcementFailed(),
            'max_tokens' => StructuredOutputException::truncated(),
            'model_context_window_exceeded' => StructuredOutputException::windowExceeded(),
            'server_timeout' => StructuredOutputException::timedOut(),
            'pause_turn' => StructuredOutputException::paused(),
            default => null,
        };

        if ($exception !== null) {
            throw $exception;
        }

        $text = null;

        foreach ($this->content as $block) {
            if ($block->type === 'text' && is_string($block->text)) {
                $text = $block->text;
            }
        }

        if ($text === null) {
            throw StructuredOutputException::noJson(null);
        }

        $value = json_decode($text, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw StructuredOutputException::noJson($text);
        }

        // the format itself, passed by mistake: its schema is what the reply answers
        if (is_array($schema) && ($schema['type'] ?? null) === 'json_schema' && is_array($schema['schema'] ?? null)) {
            $schema = $schema['schema'];
        }

        if (($errors = Schema::errors($value, $schema)) !== []) {
            throw StructuredOutputException::invalid($errors, $text);
        }

        return Schema::hydrate($schema, $value);
    }
}
