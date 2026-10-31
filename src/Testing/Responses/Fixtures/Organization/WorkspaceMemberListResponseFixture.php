<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class WorkspaceMemberListResponseFixture
{
    // the workspace members reference's example
    public const ATTRIBUTES = [
        'data' => [
            WorkspaceMemberResponseFixture::ATTRIBUTES,
        ],
        'first_id' => 'first_id',
        // composed: the last page, so a fake list ends where it starts
        'has_more' => false,
        'last_id' => 'last_id',
    ];
}
