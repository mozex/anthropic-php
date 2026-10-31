<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources\Organization;

use Anthropic\Responses\Organization\ComplianceSettingsResponse;

interface ComplianceSettingsContract
{
    /**
     * Retrieves the organization's compliance settings.
     *
     * @see https://platform.claude.com/docs/en/api/organization/compliance_settings/retrieve
     */
    public function retrieve(): ComplianceSettingsResponse;

    /**
     * Turns the Compliance API on or off.
     *
     * @see https://platform.claude.com/docs/en/api/organization/compliance_settings/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(array $parameters): ComplianceSettingsResponse;
}
