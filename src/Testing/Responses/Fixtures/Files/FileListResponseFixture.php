<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Files;

class FileListResponseFixture
{
    public const ATTRIBUTES = [
        'data' => [
            FileResponseFixture::ATTRIBUTES,
        ],
        // the GA API's page; firstId, lastId and hasMore come from it
        'next_page' => null,
    ];
}
