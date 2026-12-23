<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Environments;

class EnvironmentResponseFixture
{
    // the environments reference's example
    public const ATTRIBUTES = [
        'id' => 'env_011CZkZ9X2dpNyB7HsEFoRfW',
        'archived_at' => null,
        'config' => [
            'networking' => [
                'allow_mcp_servers' => false,
                'allow_package_managers' => true,
                'allowed_hosts' => [
                    'api.example.com',
                ],
                'type' => 'limited',
            ],
            'packages' => [
                'apt' => [],
                'cargo' => [],
                'gem' => [],
                'go' => [],
                'npm' => [],
                'pip' => [
                    'pandas',
                    'numpy',
                ],
                'type' => 'packages',
            ],
            'type' => 'cloud',
        ],
        'created_at' => '2026-03-15T10:00:00Z',
        'description' => 'Python environment with data-analysis packages.',
        'metadata' => [],
        'name' => 'python-data-analysis',
        'type' => 'environment',
        'updated_at' => '2026-03-15T10:00:00Z',
        'scope' => 'organization',
    ];
}
