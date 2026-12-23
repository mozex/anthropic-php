<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\EnvironmentsContract;
use Anthropic\Responses\Environments\DeletedEnvironmentResponse;
use Anthropic\Responses\Environments\EnvironmentListResponse;
use Anthropic\Responses\Environments\EnvironmentResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

/**
 * @phpstan-import-type EnvironmentShape from EnvironmentResponse
 * @phpstan-import-type EnvironmentListShape from EnvironmentListResponse
 */
class Environments implements EnvironmentsContract
{
    use Concerns\ManagesAgents;
    use Concerns\Paginates;
    use Concerns\Transportable;

    /**
     * Lists the environments, a page at a time (`page` takes the last page's `nextPage`), archived ones only with
     * `include_archived`.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): EnvironmentListResponse
    {
        $payload = Payload::list('environments', $parameters)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<EnvironmentListShape> $response */
        $response = $this->transporter->requestObject($payload);

        return EnvironmentListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every environment, page by page: the client follows the cursor until the last page and yields one
     * `EnvironmentResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, EnvironmentResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (EnvironmentListResponse $page): array => $page->data);
    }

    /**
     * Creates an environment, the sandbox sessions run in: `name`, and optionally `config` (`['type' => 'cloud']` with
     * its `networking`, `limited` to the hosts you allow or `unrestricted`, and its `packages` by package manager; or
     * `['type' => 'self_hosted']`), `description` and `metadata`. Many sessions can use one, each in a sandbox of its
     * own.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): EnvironmentResponse
    {
        $payload = Payload::create('environments', self::withObjects($parameters))->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<EnvironmentShape> $response */
        $response = $this->transporter->requestObject($payload);

        return EnvironmentResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves an environment.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/retrieve
     */
    public function retrieve(string $environmentId): EnvironmentResponse
    {
        $payload = Payload::retrieve('environments', $environmentId)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<EnvironmentShape> $response */
        $response = $this->transporter->requestObject($payload);

        return EnvironmentResponse::from($response->data(), $response->meta());
    }

    /**
     * Updates an environment: a field left out stays, inside `config` too, whose lists are replaced whole. Environments
     * have no versions.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $environmentId, array $parameters): EnvironmentResponse
    {
        $payload = Payload::modify('environments', $environmentId, self::withObjects($parameters))->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<EnvironmentShape> $response */
        $response = $this->transporter->requestObject($payload);

        return EnvironmentResponse::from($response->data(), $response->meta());
    }

    /**
     * Archives an environment: no new session can use it, and those running go on.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/archive
     */
    public function archive(string $environmentId): EnvironmentResponse
    {
        $payload = Payload::create(ResourceUri::path('environments', $environmentId, 'archive'), [])->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<EnvironmentShape> $response */
        $response = $this->transporter->requestObject($payload);

        return EnvironmentResponse::from($response->data(), $response->meta());
    }

    /**
     * Deletes an environment.
     *
     * @see https://platform.claude.com/docs/en/api/beta/environments/delete
     */
    public function delete(string $environmentId): DeletedEnvironmentResponse
    {
        $payload = Payload::delete('environments', $environmentId)->withBetas([self::MANAGED_AGENTS_BETA]);

        /** @var Response<array{id: string, type: string, environment_id?: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedEnvironmentResponse::from($response->data(), $response->meta());
    }
}
