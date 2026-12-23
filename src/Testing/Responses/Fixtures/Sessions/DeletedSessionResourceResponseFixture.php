<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Sessions;

class DeletedSessionResourceResponseFixture
{
    // the session resources reference's example, its ID under one name so an override gives both
    public const ATTRIBUTES = [
        'id' => 'sesrsc_011CZkZBJq5dWxk9fVLNcPht',
        'type' => 'session_resource_deleted',
    ];
}
