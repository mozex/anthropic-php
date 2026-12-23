<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Agents;

class AgentListResponseFixture
{
    // the agents reference's example, as a last page
    public const ATTRIBUTES = [
        'data' => [
            AgentResponseFixture::ATTRIBUTES,
        ],
        'next_page' => null,
    ];
}
