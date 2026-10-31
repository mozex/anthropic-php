<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class FederationIssuerListResponseFixture
{
    // the federation issuers reference's example
    public const ATTRIBUTES = [
        'data' => [
            FederationIssuerResponseFixture::ATTRIBUTES,
        ],
        // composed: the last page, so a fake list ends where it starts
        'next_page' => null,
    ];
}
