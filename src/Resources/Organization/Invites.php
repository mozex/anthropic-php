<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\InvitesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\DeletedInviteResponse;
use Anthropic\Responses\Organization\InviteListResponse;
use Anthropic\Responses\Organization\InviteResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class Invites implements InvitesContract
{
    use Paginates;
    use Transportable;

    /**
     * Lists the organization's invites, a page at a time (`after_id` takes the last page's `lastId`), filtered by
     * `email`, or by `roles` or `statuses` (`pending`, `accepted`, `expired`), each a list.
     *
     * @see https://platform.claude.com/docs/en/api/organization/invites/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): InviteListResponse
    {
        $payload = Payload::list('organizations/invites', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, accepted_at?: string|null, email: string, expires_at: string, invited_at: string, rbac_group_ids?: array<int, string>, role: string, status: string}>, first_id: ?string, last_id: ?string, has_more: bool}> $response */
        $response = $this->transporter->requestObject($payload);

        return InviteListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every invite, page by page: the client follows the cursor until the last page and yields one
     * `InviteResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, InviteResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (InviteListResponse $page): array => $page->data);
    }

    /**
     * Invites a user to join the organization: `email` and `role` (`user`, `developer`, `billing` or
     * `claude_code_user` in a Console organization, `user` or `managed` in a Claude Enterprise one, with
     * `rbac_group_ids` there). Where seats are bought, the invite takes one, and fails when none is free.
     *
     * @see https://platform.claude.com/docs/en/api/organization/invites/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): InviteResponse
    {
        $payload = Payload::create('organizations/invites', $parameters);

        /** @var Response<array{id: string, type: string, accepted_at?: string|null, email: string, expires_at: string, invited_at: string, rbac_group_ids?: array<int, string>, role: string, status: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return InviteResponse::from($response->data(), $response->meta());
    }

    /**
     * Retrieves an invite.
     *
     * @see https://platform.claude.com/docs/en/api/organization/invites/retrieve
     */
    public function retrieve(string $inviteId): InviteResponse
    {
        $payload = Payload::retrieve('organizations/invites', $inviteId);

        /** @var Response<array{id: string, type: string, accepted_at?: string|null, email: string, expires_at: string, invited_at: string, rbac_group_ids?: array<int, string>, role: string, status: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return InviteResponse::from($response->data(), $response->meta());
    }

    /**
     * Deletes a pending invite.
     *
     * @see https://platform.claude.com/docs/en/api/organization/invites/delete
     */
    public function delete(string $inviteId): DeletedInviteResponse
    {
        $payload = Payload::delete('organizations/invites', $inviteId);

        /** @var Response<array{id: string, type: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedInviteResponse::from($response->data(), $response->meta());
    }
}
