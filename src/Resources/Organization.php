<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\OrganizationContract;
use Anthropic\Resources\Organization\ApiKeys;
use Anthropic\Resources\Organization\Invites;
use Anthropic\Resources\Organization\RateLimits;
use Anthropic\Resources\Organization\Users;
use Anthropic\Resources\Organization\Workspaces;
use Anthropic\Responses\Organization\OrganizationResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;

class Organization implements OrganizationContract
{
    use Concerns\Transportable;

    /**
     * Retrieves the organization the credential belongs to.
     *
     * @see https://platform.claude.com/docs/en/api/organization/retrieve
     */
    public function retrieve(): OrganizationResponse
    {
        $payload = Payload::retrieve('organizations', 'me');

        /** @var Response<array{id: string, type: string, name: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return OrganizationResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists, retrieves, updates and removes the organization's members.
     */
    public function users(): Users
    {
        return new Users($this->transporter);
    }

    /**
     * Lists, creates, retrieves and deletes the organization's invites.
     */
    public function invites(): Invites
    {
        return new Invites($this->transporter);
    }

    /**
     * Lists, retrieves and updates the organization's API keys.
     */
    public function apiKeys(): ApiKeys
    {
        return new ApiKeys($this->transporter);
    }

    /**
     * Lists the organization's rate limits.
     */
    public function rateLimits(): RateLimits
    {
        return new RateLimits($this->transporter);
    }

    /**
     * Lists, creates, retrieves, updates and archives the organization's workspaces; `members()` and `rateLimits()`
     * on it reach a workspace's members and rate limits.
     */
    public function workspaces(): Workspaces
    {
        return new Workspaces($this->transporter);
    }
}
