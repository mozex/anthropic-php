<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Sessions;

class SessionResourceListResponseFixture
{
    // the session resources reference's example, as a last page
    public const ATTRIBUTES = [
        'data' => [
            [
                'id' => 'sesrsc_011CZkZBJq5dWxk9fVLNcPht',
                'created_at' => '2026-03-15T10:00:00Z',
                'file_id' => 'file_011CNha8iCJcU1wXNR6q4V8w',
                'mount_path' => '/uploads/receipt.pdf',
                'type' => 'file',
                'updated_at' => '2026-03-15T10:00:00Z',
            ],
            [
                'id' => 'sesrsc_011CZkZCKr6eXym1gWMPdQiu',
                'created_at' => '2026-03-15T10:00:00Z',
                'mount_path' => '/workspace/example-repo',
                'type' => 'github_repository',
                'updated_at' => '2026-03-15T10:00:00Z',
                'url' => 'https://github.com/example-org/example-repo',
                'checkout' => [
                    'name' => 'main',
                    'type' => 'branch',
                ],
            ],
        ],
        'next_page' => null,
    ];
}
