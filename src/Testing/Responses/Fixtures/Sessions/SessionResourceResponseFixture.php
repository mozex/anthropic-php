<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Sessions;

class SessionResourceResponseFixture
{
    // the session resources reference's example of a file
    public const ATTRIBUTES = [
        'id' => 'sesrsc_011CZkZBJq5dWxk9fVLNcPht',
        'created_at' => '2026-03-15T10:00:00Z',
        'file_id' => 'file_011CNha8iCJcU1wXNR6q4V8w',
        'mount_path' => '/uploads/receipt.pdf',
        'type' => 'file',
        'updated_at' => '2026-03-15T10:00:00Z',
    ];
}
