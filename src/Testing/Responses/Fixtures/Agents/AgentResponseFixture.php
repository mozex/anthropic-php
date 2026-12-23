<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Agents;

class AgentResponseFixture
{
    // the agents reference's example
    public const ATTRIBUTES = [
        'id' => 'agent_011CZkYpogX7uDKUyvBTophP',
        'archived_at' => null,
        'created_at' => '2026-03-15T10:00:00Z',
        'description' => 'A general-purpose starter agent.',
        'execution_identity' => [
            'type' => 'service_account',
        ],
        'mcp_servers' => [
            [
                'name' => 'example-mcp',
                'type' => 'url',
                'url' => 'https://example-server.modelcontextprotocol.io/sse',
            ],
        ],
        'metadata' => [
            'foo' => 'bar',
        ],
        'model' => [
            'id' => 'claude-opus-5-5',
            'effort' => [
                'type' => 'low',
            ],
            'inference_geo' => 'inference_geo',
            'speed' => 'standard',
        ],
        'multiagent' => null,
        'name' => 'My First Agent',
        'skills' => [
            [
                'skill_id' => 'xlsx',
                'type' => 'anthropic',
                'version' => '1',
            ],
            [
                'skill_id' => 'skill_011CZkZFNu9hAbo3jZPRgTmx',
                'type' => 'custom',
                'version' => '2',
            ],
        ],
        'system' => 'You are a general-purpose agent that can research, write code, run commands, and use connected tools to complete the user\'s task end to end.',
        'tools' => [
            [
                'configs' => [],
                'default_config' => [
                    'enabled' => true,
                    'permission_policy' => [
                        'type' => 'always_ask',
                    ],
                ],
                'type' => 'agent_toolset_20260401',
            ],
        ],
        'type' => 'agent',
        'updated_at' => '2026-03-15T10:00:00Z',
        'version' => 1,
    ];
}
