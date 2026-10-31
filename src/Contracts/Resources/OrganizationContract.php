<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Contracts\Resources\Organization\AnalyticsContract;
use Anthropic\Contracts\Resources\Organization\ApiKeysContract;
use Anthropic\Contracts\Resources\Organization\ComplianceSettingsContract;
use Anthropic\Contracts\Resources\Organization\CostReportContract;
use Anthropic\Contracts\Resources\Organization\ExternalKeysContract;
use Anthropic\Contracts\Resources\Organization\FederationContract;
use Anthropic\Contracts\Resources\Organization\InvitesContract;
use Anthropic\Contracts\Resources\Organization\RateLimitsContract;
use Anthropic\Contracts\Resources\Organization\ServiceAccountsContract;
use Anthropic\Contracts\Resources\Organization\UsageReportContract;
use Anthropic\Contracts\Resources\Organization\UsersContract;
use Anthropic\Contracts\Resources\Organization\WorkspacesContract;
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

    /**
     * Lists, creates, retrieves, updates and archives the organization's workspaces, and reaches their members,
     * service accounts and rate limits.
     */
    public function workspaces(): WorkspacesContract;

    /**
     * Lists, creates, retrieves, updates and archives the organization's service accounts, and reaches their
     * workspaces. These calls take an `org:admin` OAuth token, never an Admin API key.
     */
    public function serviceAccounts(): ServiceAccountsContract;

    /**
     * Retrieves and updates the organization's compliance settings: whether the Compliance API is on.
     */
    public function complianceSettings(): ComplianceSettingsContract;

    /**
     * Lists, creates, retrieves, updates and archives the organization's federation issuers and rules, and reaches
     * the workspaces a rule is enabled for. These calls take an `org:admin` OAuth token, never an Admin API key.
     */
    public function federation(): FederationContract;

    /**
     * Registers, lists, retrieves, updates, deletes and validates the organization's external keys: its
     * customer-managed encryption keys.
     */
    public function externalKeys(): ExternalKeysContract;

    /**
     * Retrieves the organization's Messages API usage and its Claude Code usage. The Messages report is part of the
     * legacy Usage and Cost API: `analytics()` is the current one.
     */
    public function usageReport(): UsageReportContract;

    /**
     * Retrieves the organization's costs. Part of the legacy Usage and Cost API: `analytics()` is the current one.
     */
    public function costReport(): CostReportContract;

    /**
     * Lists the organization's token usage and cost, broken out by the dimensions you choose: the Usage and Cost
     * Analytics API, in beta.
     */
    public function analytics(): AnalyticsContract;
}
