<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Sessions;

class SessionListResponseFixture
{
    // the sessions reference's example, as the only page
    public const ATTRIBUTES = [
        'data' => [
            SessionResponseFixture::ATTRIBUTES,
        ],
        'next_page' => null,
        'prev_page' => null,
    ];
}
