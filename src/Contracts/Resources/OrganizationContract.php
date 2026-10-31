<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Contracts\Resources\Organization\ApiKeysContract;
use Anthropic\Contracts\Resources\Organization\InvitesContract;
use Anthropic\Contracts\Resources\Organization\RateLimitsContract;
use Anthropic\Contracts\Resources\Organization\UsersContract;
use Anthropic\Responses\Organization\OrganizationResponse;

interface OrganizationContract
{
    /**
     * Retrieves the organization the credential belongs to.
     *
     * @see https://platform.claude.com/docs/en/api/organization/retrieve
     */
    public function retrieve(): OrganizationResponse;

    /**
     * Lists, retrieves, updates and removes the organization's members.
     */
    public function users(): UsersContract;

    /**
     * Lists, creates, retrieves and deletes the organization's invites.
     */
    public function invites(): InvitesContract;

    /**
     * Lists, retrieves and updates the organization's API keys.
     */
    public function apiKeys(): ApiKeysContract;

    /**
     * Lists the organization's rate limits.
     */
    public function rateLimits(): RateLimitsContract;
}
