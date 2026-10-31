<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class WorkspaceResponseFixture
{
    // the workspaces reference's example
    public const ATTRIBUTES = [
        'id' => 'wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ',
        'archived_at' => '2024-11-01T23:59:27.427722Z',
        'compartment_id' => 'f8a7b6c5-4d3e-4f1a-8b9c-0d1e2f3a4b5c',
        'created_at' => '2024-10-30T23:58:27.427722Z',
        'data_residency' => [
            'allowed_inference_geos' => 'unrestricted',
            'default_inference_geo' => 'global',
            'workspace_geo' => 'us',
        ],
        'display_color' => '#6C5BB9',
        'external_key_id' => 'ekey_01SDCCSbTxrXDpWc1phhtcfK',
        'name' => 'Workspace Name',
        'tags' => [
            'env' => 'prod',
            'team' => 'platform',
        ],
        'type' => 'workspace',
        'user_profile_id' => 'uprof_01SDCCSbTxrXDpWc1phhtcfK',
    ];
}
