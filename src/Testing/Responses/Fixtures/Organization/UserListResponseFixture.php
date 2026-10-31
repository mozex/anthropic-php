<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class UserListResponseFixture
{
    // the users reference's example
    public const ATTRIBUTES = [
        'data' => [
            UserResponseFixture::ATTRIBUTES,
        ],
        'first_id' => 'first_id',
        // composed: the last page, so a fake list ends where it starts
        'has_more' => false,
        'last_id' => 'last_id',
    ];
}
