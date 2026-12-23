<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Sessions;

class SessionEventListResponseFixture
{
    // the session events reference's example, as a last page
    public const ATTRIBUTES = [
        'data' => [
            [
                'id' => 'sevt_011CZkZGPp1iBcp4kaQSihUm',
                'content' => [
                    ['text' => 'Where is my order #1234?', 'type' => 'text'],
                ],
                'type' => 'user.message',
                'processed_at' => '2026-03-15T10:00:00Z',
            ],
            [
                'id' => 'sevt_011CZkZHPq1jCdq5mbRTjiVn',
                'content' => [
                    ['text' => 'Let me look up order #1234 for you.', 'type' => 'text'],
                ],
                'processed_at' => '2026-03-15T10:00:00Z',
                'type' => 'agent.message',
            ],
        ],
        'next_page' => null,
    ];
}
