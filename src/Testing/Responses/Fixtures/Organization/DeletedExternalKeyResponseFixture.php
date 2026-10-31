<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class DeletedExternalKeyResponseFixture
{
    // the external keys reference's example
    public const ATTRIBUTES = [
        'id' => 'ekey_01AbCdEfGhIjKlMnOpQrStUv',
        'type' => 'external_key_deleted',
    ];
}
