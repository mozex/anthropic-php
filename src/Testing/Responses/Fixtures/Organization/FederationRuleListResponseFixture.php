<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class FederationRuleListResponseFixture
{
    // the federation rules reference's example
    public const ATTRIBUTES = [
        'data' => [
            FederationRuleResponseFixture::ATTRIBUTES,
        ],
        // composed: the last page, so a fake list ends where it starts
        'next_page' => null,
    ];
}
