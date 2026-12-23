<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Sessions;

class SentSessionEventsResponseFixture
{
    // the session events reference's example, with an ID that isn't in the list's, so follow() gives what it sent
    public const ATTRIBUTES = [
        'data' => [
            [
                'id' => 'sevt_fake_sent',
                'content' => [
                    ['text' => 'Where is my order #1234?', 'type' => 'text'],
                ],
                'type' => 'user.message',
                'processed_at' => '2026-03-15T10:00:00Z',
            ],
        ],
    ];
}
