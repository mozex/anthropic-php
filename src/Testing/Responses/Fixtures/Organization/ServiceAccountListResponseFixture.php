<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ServiceAccountListResponseFixture
{
    // the service accounts reference's example
    public const ATTRIBUTES = [
        'data' => [
            ServiceAccountResponseFixture::ATTRIBUTES,
        ],
        // composed: the last page, so a fake list ends where it starts
        'next_page' => null,
    ];
}
