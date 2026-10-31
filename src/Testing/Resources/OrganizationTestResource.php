<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\OrganizationContract;
use Anthropic\Resources\Organization;
use Anthropic\Responses\Organization\OrganizationResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Anthropic\Testing\Resources\Organization\AnalyticsTestResource;
use Anthropic\Testing\Resources\Organization\ApiKeysTestResource;
use Anthropic\Testing\Resources\Organization\ComplianceSettingsTestResource;
use Anthropic\Testing\Resources\Organization\CostReportTestResource;
use Anthropic\Testing\Resources\Organization\ExternalKeysTestResource;
use Anthropic\Testing\Resources\Organization\FederationTestResource;
use Anthropic\Testing\Resources\Organization\InvitesTestResource;
use Anthropic\Testing\Resources\Organization\RateLimitsTestResource;
use Anthropic\Testing\Resources\Organization\ServiceAccountsTestResource;
use Anthropic\Testing\Resources\Organization\UsageReportTestResource;
use Anthropic\Testing\Resources\Organization\UsersTestResource;
use Anthropic\Testing\Resources\Organization\WorkspacesTestResource;

class OrganizationTestResource implements OrganizationContract
{
    use Testable;

    protected function resource(): string
    {
        return Organization::class;
    }

    public function retrieve(): OrganizationResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function users(): UsersTestResource
    {
        return new UsersTestResource($this->fake);
    }

    public function invites(): InvitesTestResource
    {
        return new InvitesTestResource($this->fake);
    }

    public function apiKeys(): ApiKeysTestResource
    {
        return new ApiKeysTestResource($this->fake);
    }

    public function rateLimits(): RateLimitsTestResource
    {
        return new RateLimitsTestResource($this->fake);
    }

    public function workspaces(): WorkspacesTestResource
    {
        return new WorkspacesTestResource($this->fake);
    }

    public function serviceAccounts(): ServiceAccountsTestResource
    {
        return new ServiceAccountsTestResource($this->fake);
    }

    public function complianceSettings(): ComplianceSettingsTestResource
    {
        return new ComplianceSettingsTestResource($this->fake);
    }

    public function federation(): FederationTestResource
    {
        return new FederationTestResource($this->fake);
    }

    public function externalKeys(): ExternalKeysTestResource
    {
        return new ExternalKeysTestResource($this->fake);
    }

    public function usageReport(): UsageReportTestResource
    {
        return new UsageReportTestResource($this->fake);
    }

    public function costReport(): CostReportTestResource
    {
        return new CostReportTestResource($this->fake);
    }

    public function analytics(): AnalyticsTestResource
    {
        return new AnalyticsTestResource($this->fake);
    }
}
