<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\DeletedInviteResponse;
use Anthropic\Responses\Organization\InviteListResponse;
use Anthropic\Responses\Organization\InviteResponse;
use Generator;

interface InvitesContract
{
    /**
     * Lists the organization's invites.
     *
     * @see https://platform.claude.com/docs/en/api/organization/invites/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): InviteListResponse;

    /**
     * Lists every invite, page by page: the client follows the cursor until the last page and yields one
     * `InviteResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, InviteResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Invites a user to join the organization by email.
     *
     * @see https://platform.claude.com/docs/en/api/organization/invites/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): InviteResponse;

    /**
     * Retrieves an invite.
     *
     * @see https://platform.claude.com/docs/en/api/organization/invites/retrieve
     */
    public function retrieve(string $inviteId): InviteResponse;

    /**
     * Deletes a pending invite.
     *
     * @see https://platform.claude.com/docs/en/api/organization/invites/delete
     */
    public function delete(string $inviteId): DeletedInviteResponse;
}
