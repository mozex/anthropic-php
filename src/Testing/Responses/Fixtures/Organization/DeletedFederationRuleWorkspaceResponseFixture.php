<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class DeletedFederationRuleWorkspaceResponseFixture
{
    // the federation rule workspaces reference's example
    public const ATTRIBUTES = [
        'federation_rule_id' => 'federation_rule_id',
        'type' => 'federation_rule_workspace_deleted',
        'workspace_id' => 'workspace_id',
    ];
}
