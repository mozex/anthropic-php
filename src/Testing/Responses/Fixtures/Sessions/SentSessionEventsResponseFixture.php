<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Sessions;

class SentSessionEventsResponseFixture
{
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
        ],
    ];
}
