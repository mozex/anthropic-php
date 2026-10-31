<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ComplianceSettingsResponseFixture
{
    // the compliance settings reference's example
    public const ATTRIBUTES = [
        'state' => [
            'type' => 'enabled',
        ],
        'type' => 'compliance_settings',
    ];
}
