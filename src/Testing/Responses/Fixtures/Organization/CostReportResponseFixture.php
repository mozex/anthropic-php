<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class CostReportResponseFixture
{
    // the cost report reference's example
    public const ATTRIBUTES = [
        'data' => [
            [
                'ending_at' => '2025-08-02T00:00:00Z',
                'results' => [
                    [
                        'amount' => '123.78912',
                        'context_window' => '0-200k',
                        'cost_type' => 'tokens',
                        'currency' => 'USD',
                        'description' => 'Claude Opus 5.5 Usage - Input Tokens',
                        'inference_geo' => 'global',
                        'model' => 'claude-opus-5-5',
                        'service_tier' => 'standard',
                        'speed' => 'standard',
                        'token_type' => 'cache_creation.ephemeral_1h_input_tokens',
                        'workspace_id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
                    ],
                ],
                'starting_at' => '2025-08-01T00:00:00Z',
            ],
        ],
        // composed: the last page, so a fake report ends where it starts
        'has_more' => false,
        'next_page' => null,
    ];
}
