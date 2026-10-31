<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class FederationRuleWorkspaceListResponseFixture
{
    // the federation rule workspaces reference's example
    public const ATTRIBUTES = [
        'data' => [
            FederationRuleWorkspaceResponseFixture::ATTRIBUTES,
        ],
        // composed: null, as the reference says this list always answers, so a fake list ends where it starts
        'next_page' => null,
    ];
}
