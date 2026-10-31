<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ServiceAccountWorkspaceMemberListResponseFixture
{
    // the service account workspace references' example, the same on both sides
    public const ATTRIBUTES = [
        'data' => [
            ServiceAccountWorkspaceMemberResponseFixture::ATTRIBUTES,
        ],
        // composed: the last page, so a fake list ends where it starts
        'next_page' => null,
    ];
}
