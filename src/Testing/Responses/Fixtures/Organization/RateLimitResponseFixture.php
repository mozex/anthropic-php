<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class RateLimitResponseFixture
{
    // the rate limits reference's example, in 2026-10-21's shape
    public const ATTRIBUTES = [
        'id' => 'id',
        'group' => [
            'id' => 'id',
            'display_name' => 'display_name',
            'type' => 'model_group',
        ],
        'limits' => [
            [
                'type' => 'type',
                'value' => 0,
            ],
        ],
        'models' => [
            'string',
        ],
        'type' => 'rate_limit',
    ];
}
