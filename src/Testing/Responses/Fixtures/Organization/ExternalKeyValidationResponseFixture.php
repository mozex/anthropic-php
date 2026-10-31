<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ExternalKeyValidationResponseFixture
{
    // the external keys reference's example
    public const ATTRIBUTES = [
        'error' => 'error',
        'status' => 'failure',
        'type' => 'external_key_validation',
    ];
}
