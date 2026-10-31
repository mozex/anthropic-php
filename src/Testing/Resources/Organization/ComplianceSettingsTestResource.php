<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\ComplianceSettingsContract;
use Anthropic\Resources\Organization\ComplianceSettings;
use Anthropic\Responses\Organization\ComplianceSettingsResponse;
use Anthropic\Testing\Resources\Concerns\Testable;

class ComplianceSettingsTestResource implements ComplianceSettingsContract
{
    use Testable;

    protected function resource(): string
    {
        return ComplianceSettings::class;
    }

    public function retrieve(): ComplianceSettingsResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function update(array $parameters): ComplianceSettingsResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
