<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ClaudeCodeUsageReportResponseFixture
{
    // the Claude Code usage report reference's example
    public const ATTRIBUTES = [
        'data' => [
            [
                'actor' => [
                    'email_address' => 'user@emaildomain.com',
                    'type' => 'user_actor',
                ],
                'core_metrics' => [
                    'commits_by_claude_code' => 8,
                    'lines_of_code' => [
                        'added' => 342,
                        'removed' => 128,
                    ],
                    'num_sessions' => 15,
                    'pull_requests_by_claude_code' => 2,
                ],
                'customer_type' => 'api',
                'date' => '2025-08-08T00:00:00Z',
                'is_remote' => false,
                'model_breakdown' => [
                    [
                        'estimated_cost' => [
                            'amount' => 186,
                            'currency' => 'USD',
                        ],
                        'model' => 'claude-opus-5-5',
                        'tokens' => [
                            'cache_creation' => 2340,
                            'cache_read' => 8790,
                            'input' => 45230,
                            'output' => 12450,
                        ],
                    ],
                    [
                        'estimated_cost' => [
                            'amount' => 42,
                            'currency' => 'USD',
                        ],
                        'model' => 'claude-sonnet-5-5',
                        'tokens' => [
                            'cache_creation' => 890,
                            'cache_read' => 3420,
                            'input' => 23100,
                            'output' => 5680,
                        ],
                    ],
                ],
                'organization_id' => '12345678-1234-5678-1234-567812345678',
                'terminal_type' => 'iTerm.app',
                'tool_actions' => [
                    'edit_tool' => [
                        'accepted' => 25,
                        'rejected' => 3,
                    ],
                    'multi_edit_tool' => [
                        'accepted' => 12,
                        'rejected' => 1,
                    ],
                    'notebook_edit_tool' => [
                        'accepted' => 5,
                        'rejected' => 2,
                    ],
                    'write_tool' => [
                        'accepted' => 8,
                        'rejected' => 0,
                    ],
                ],
                'subscription_type' => 'enterprise',
            ],
        ],
        // composed: the last page, so a fake report ends where it starts
        'has_more' => false,
        'next_page' => null,
    ];
}
