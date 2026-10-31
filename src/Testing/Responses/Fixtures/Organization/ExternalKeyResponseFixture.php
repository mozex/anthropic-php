<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\Organization;

class ExternalKeyResponseFixture
{
    // the external keys reference's example
    public const ATTRIBUTES = [
        'id' => 'ekey_01SDCCSbTxrXDpWc1phhtcfK',
        'attachment' => [
            'type' => 'attached',
        ],
        'created_at' => '2024-10-30T23:58:27.427722Z',
        'display_name' => 'prod-us-key',
        'geo' => 'us',
        'provider_config' => [
            'kms_arn' => 'arn:aws:kms:us-east-1:111122223333:key/abcd1234-5678-90ab-cdef-000011112222',
            'type' => 'aws',
            'region' => 'us-east-1',
            'role_arn' => 'arn:aws:iam::111122223333:role/anthropic-cmek',
        ],
        'type' => 'external_key',
        'updated_at' => '2024-10-30T23:58:27.427722Z',
        'user_profile_id' => 'uprof_01SDCCSbTxrXDpWc1phhtcfK',
    ];
}
