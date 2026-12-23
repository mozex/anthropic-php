<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Environments;

class EnvironmentListResponseFixture
{
    // the environments reference's example, as a last page
    public const ATTRIBUTES = [
        'data' => [
            EnvironmentResponseFixture::ATTRIBUTES,
        ],
        'next_page' => null,
    ];
}
