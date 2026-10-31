<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\DeletedExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyListResponse;
use Anthropic\Responses\Organization\ExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyValidationResponse;
use Generator;

interface ExternalKeysContract
{
    /**
     * Registers a customer-managed encryption key.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): ExternalKeyResponse;

    /**
     * Lists the organization's external keys.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): ExternalKeyListResponse;

    /**
     * Lists every external key, page by page: the client follows the cursor until the last page and yields one
     * `ExternalKeyResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, ExternalKeyResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Retrieves an external key.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/retrieve
     */
    public function retrieve(string $externalKeyId): ExternalKeyResponse;

    /**
     * Updates an external key.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(string $externalKeyId, array $parameters): ExternalKeyResponse;

    /**
     * Deletes an external key.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/delete
     */
    public function delete(string $externalKeyId): DeletedExternalKeyResponse;

    /**
     * Validates an external key against its KMS.
     *
     * @see https://platform.claude.com/docs/en/api/organization/external_keys/validate
     */
    public function validate(string $externalKeyId): ExternalKeyValidationResponse;
}
