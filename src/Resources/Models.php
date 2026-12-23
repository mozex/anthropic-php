<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\ModelsContract;
use Anthropic\Responses\Models\ListResponse;
use Anthropic\Responses\Models\RetrieveResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class Models implements ModelsContract
{
    use Concerns\Paginates;
    use Concerns\Transportable;

    /**
     * Lists the currently available models.
     *
     * @see https://platform.claude.com/docs/en/api/models/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): ListResponse
    {
        $payload = Payload::list('models', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, created_at: string, display_name: string, max_input_tokens?: int|null, max_tokens?: int|null, capabilities?: array{batch: array{supported: bool}, citations: array{supported: bool}, code_execution: array{supported: bool}, context_management: array<string, bool|array{supported: bool}|null>, effort: array{supported: bool, low: array{supported: bool}, medium: array{supported: bool}, high: array{supported: bool}, max: array{supported: bool}, xhigh?: array{supported: bool}|null}, image_input: array{supported: bool}, pdf_input: array{supported: bool}, structured_outputs: array{supported: bool}, thinking: array{supported: bool, types: array{adaptive: array{supported: bool}, enabled: array{supported: bool}, disabled?: array{supported: bool}, between_tools?: array{supported: bool}}}, server_tools?: array{supported: bool, code_execution: array{supported: bool}, web_search: array{supported: bool}}, compaction?: array{supported: bool, summarize: array{supported: bool}}|null, async_tools?: array{supported: bool}|null}|null, deprecated_at?: string|null, lifecycle?: string, line?: string|null, retires_at?: string|null, allowed_fallback_models?: array<int, string>|null}>, first_id?: string|null, last_id?: string|null, has_more: bool}> $response */
        $response = $this->transporter->requestObject($payload);

        return ListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every model, page by page: the client follows the cursor until the last page and yields one
     * `RetrieveResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, RetrieveResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (ListResponse $page): array => $page->data);
    }

    /**
     * Gets information about a specific model.
     *
     * @see https://platform.claude.com/docs/en/api/models/retrieve
     */
    public function retrieve(string $model): RetrieveResponse
    {
        // a gateway's model name can hold slashes (`anthropic/claude-opus-5-6`), which stay
        $path = explode('/', $model);
        $id = array_pop($path);

        $payload = Payload::retrieve(ResourceUri::path('models', ...$path), $id);

        /** @var Response<array{id: string, type: string, created_at: string, display_name: string, max_input_tokens?: int|null, max_tokens?: int|null, capabilities?: array{batch: array{supported: bool}, citations: array{supported: bool}, code_execution: array{supported: bool}, context_management: array<string, bool|array{supported: bool}|null>, effort: array{supported: bool, low: array{supported: bool}, medium: array{supported: bool}, high: array{supported: bool}, max: array{supported: bool}, xhigh?: array{supported: bool}|null}, image_input: array{supported: bool}, pdf_input: array{supported: bool}, structured_outputs: array{supported: bool}, thinking: array{supported: bool, types: array{adaptive: array{supported: bool}, enabled: array{supported: bool}, disabled?: array{supported: bool}, between_tools?: array{supported: bool}}}, server_tools?: array{supported: bool, code_execution: array{supported: bool}, web_search: array{supported: bool}}, compaction?: array{supported: bool, summarize: array{supported: bool}}|null, async_tools?: array{supported: bool}|null}|null, deprecated_at?: string|null, lifecycle?: string, line?: string|null, retires_at?: string|null, allowed_fallback_models?: array<int, string>|null}> $response */
        $response = $this->transporter->requestObject($payload);

        return RetrieveResponse::from($response->data(), $response->meta());
    }
}
