<?php

declare(strict_types=1);

namespace Anthropic\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ComplianceSettingsContract;
use Anthropic\Resources\Concerns\Transportable;
use Anthropic\Responses\Organization\ComplianceSettingsResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;

class ComplianceSettings implements ComplianceSettingsContract
{
    use Transportable;

    /**
     * Retrieves the organization's compliance settings: whether the Compliance API is on.
     *
     * @see https://platform.claude.com/docs/en/api/organization/compliance_settings/retrieve
     */
    public function retrieve(): ComplianceSettingsResponse
    {
        $payload = Payload::retrieve('organizations', 'compliance_settings');

        /** @var Response<array{type: string, state: array{type: string}}> $response */
        $response = $this->transporter->requestObject($payload);

        return ComplianceSettingsResponse::from($response->data(), $response->meta());
    }

    /**
     * Turns the Compliance API on or off: `state`, `['type' => 'enabled']` or `['type' => 'disabled']`, or the string
     * shorthand `enabled` or `disabled`. Sending the current state changes nothing.
     *
     * @see https://platform.claude.com/docs/en/api/organization/compliance_settings/update
     *
     * @param  array<string, mixed>  $parameters
     */
    public function update(array $parameters): ComplianceSettingsResponse
    {
        $payload = Payload::create('organizations/compliance_settings', $parameters);

        /** @var Response<array{type: string, state: array{type: string}}> $response */
        $response = $this->transporter->requestObject($payload);

        return ComplianceSettingsResponse::from($response->data(), $response->meta());
    }
}
