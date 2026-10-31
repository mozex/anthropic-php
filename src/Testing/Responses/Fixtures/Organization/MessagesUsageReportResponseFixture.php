<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class MessagesUsageReportResponseFixture
{
    // the Messages usage report reference's example
    public const ATTRIBUTES = [
        'data' => [
            [
                'ending_at' => '2025-08-02T00:00:00Z',
                'results' => [
                    [
                        'account_id' => 'user_01WxYzAbCdEfGhJkMnPqRsTu',
                        'api_key_id' => 'apikey_01Rj2N8SVvo6BePZj99NhmiT',
                        'cache_creation' => [
                            'ephemeral_1h_input_tokens' => 0,
                            'ephemeral_5m_input_tokens' => 0,
                        ],
                        'cache_read_input_tokens' => 200,
                        'context_window' => '0-200k',
                        'inference_geo' => 'global',
                        'model' => 'claude-opus-5-5',
                        'output_tokens' => 500,
                        'server_tool_use' => [
                            'web_search_requests' => 10,
                        ],
                        'service_account_id' => 'svac_01Hk3R9TWxq7CfQak00OiVw4',
                        'service_tier' => 'standard',
                        'speed' => 'standard',
                        'uncached_input_tokens' => 1500,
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
