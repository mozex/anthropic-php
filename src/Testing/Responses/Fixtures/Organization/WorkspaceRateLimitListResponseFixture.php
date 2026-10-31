<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class WorkspaceRateLimitListResponseFixture
{
    public const ATTRIBUTES = [
        'data' => [
            WorkspaceRateLimitResponseFixture::ATTRIBUTES,
        ],
        // composed: the last page, so a fake list ends where it starts
        'next_page' => null,
    ];
}
