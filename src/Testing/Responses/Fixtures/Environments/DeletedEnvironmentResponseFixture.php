<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Environments;

class DeletedEnvironmentResponseFixture
{
    // the environments reference's example, its ID under one name so an override gives both
    public const ATTRIBUTES = [
        'id' => 'env_011CZkZ9X2dpNyB7HsEFoRfW',
        'type' => 'environment_deleted',
    ];
}
