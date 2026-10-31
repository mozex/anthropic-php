<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\InvitesContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\Invites;
use Anthropic\Responses\Organization\DeletedInviteResponse;
use Anthropic\Responses\Organization\InviteListResponse;
use Anthropic\Responses\Organization\InviteResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class InvitesTestResource implements InvitesContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return Invites::class;
    }

    public function list(array $parameters = []): InviteListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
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

    public function create(array $parameters): InviteResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function retrieve(string $inviteId): InviteResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function delete(string $inviteId): DeletedInviteResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
