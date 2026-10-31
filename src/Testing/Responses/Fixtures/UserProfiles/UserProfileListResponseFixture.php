<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\UserProfiles;

class UserProfileListResponseFixture
{
    public const ATTRIBUTES = [
        'data' => [
            UserProfileResponseFixture::ATTRIBUTES,
        ],
        // composed: the last page, so a fake list ends where it starts
        'next_page' => null,
    ];
}
