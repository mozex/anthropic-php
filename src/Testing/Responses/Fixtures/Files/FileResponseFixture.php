<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Files;

class FileResponseFixture
{
    public const ATTRIBUTES = [
        'id' => 'file_011CNha8iCJcU1wXNR6q4V8w',
        'type' => 'file',
        'filename' => 'document.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024000,
        'created_at' => '2025-01-01T00:00:00Z',
        'downloadable' => false,
        // the GA API sends it on every file, null when the file doesn't expire
        'expires_at' => null,
    ];
}
