<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ServiceAccountResponseFixture
{
    // the service accounts reference's example
    public const ATTRIBUTES = [
        'id' => 'svac_01SDCCSbTxrXDpWc1phhtcfK',
        'archived_at' => '2019-12-27T18:11:19.117Z',
        'archived_by_actor_id' => 'archived_by_actor_id',
        'created_at' => '2024-10-30T23:58:27.427722Z',
        'created_by_actor_id' => 'created_by_actor_id',
        'description' => 'description',
        'name' => 'ci-deploy-bot',
        'organization_role' => 'admin',
        'type' => 'service_account',
        'updated_at' => '2024-10-30T23:58:27.427722Z',
        'updated_by_actor_id' => 'updated_by_actor_id',
    ];
}
