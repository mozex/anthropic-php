<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\OrganizationContract;
use Anthropic\Resources\Organization\Analytics;
use Anthropic\Resources\Organization\ApiKeys;
use Anthropic\Resources\Organization\ComplianceSettings;
use Anthropic\Resources\Organization\CostReport;
use Anthropic\Resources\Organization\ExternalKeys;
use Anthropic\Resources\Organization\Federation;
use Anthropic\Resources\Organization\Invites;
use Anthropic\Resources\Organization\RateLimits;
use Anthropic\Resources\Organization\ServiceAccounts;
use Anthropic\Resources\Organization\UsageReport;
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
     * Lists, creates, retrieves, updates and archives the organization's workspaces; `members()`,
     * `serviceAccounts()` and `rateLimits()` on it reach a workspace's members, service accounts and rate limits.
     */
    public function workspaces(): Workspaces
    {
        return new Workspaces($this->transporter);
    }

    /**
     * Lists, creates, retrieves, updates and archives the organization's service accounts; `workspaces()` on it
     * reaches a service account's workspaces. These calls take an `org:admin` OAuth token, never an Admin API key.
     */
    public function serviceAccounts(): ServiceAccounts
    {
        return new ServiceAccounts($this->transporter);
    }

    /**
     * Retrieves and updates the organization's compliance settings: whether the Compliance API is on.
     */
    public function complianceSettings(): ComplianceSettings
    {
        return new ComplianceSettings($this->transporter);
    }

    /**
     * Reaches the organization's workload identity federation: `issuers()` (the OIDC identity providers it trusts)
     * and `rules()` (which of their tokens act as which service account, and in which workspaces). These calls take
     * an `org:admin` OAuth token, never an Admin API key.
     */
    public function federation(): Federation
    {
        return new Federation($this->transporter);
    }

    /**
     * Registers, lists, retrieves, updates, deletes and validates the organization's external keys: its
     * customer-managed encryption keys, which a workspace attaches through its `external_key_id`.
     */
    public function externalKeys(): ExternalKeys
    {
        return new ExternalKeys($this->transporter);
    }

    /**
     * Retrieves the organization's Messages API usage (`retrieveMessages()`) and its Claude Code usage
     * (`retrieveClaudeCode()`). The Messages report is part of the legacy Usage and Cost API: `analytics()` is the
     * current one.
     */
    public function usageReport(): UsageReport
    {
        return new UsageReport($this->transporter);
    }

    /**
     * Retrieves the organization's costs in daily buckets. Part of the legacy Usage and Cost API: `analytics()` is the
     * current one.
     */
    public function costReport(): CostReport
    {
        return new CostReport($this->transporter);
    }

    /**
     * Lists the organization's token usage (`usage()`) and cost (`cost()`), broken out by the dimensions you choose:
     * the Usage and Cost Analytics API, whose beta its calls add for you.
     */
    public function analytics(): Analytics
    {
        return new Analytics($this->transporter);
    }
}
