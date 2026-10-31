<?php

declare(strict_types=1);

namespace Anthropic\Testing\Responses\Fixtures\UserProfiles;

class UserProfileResponseFixture
{
    // the user profiles reference's example
    public const ATTRIBUTES = [
        'id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9',
        'access_type' => 'application',
        'created_at' => '2026-03-15T10:00:00Z',
        'enforcement_actions' => [
            [
                'id' => 'enac_011CZkZCu8hGbp5mYRQgUmz9',
                'action' => 'verify',
                'expires_at' => null,
                'opened_at' => '2026-10-02T19:30:00Z',
                'reason' => 'fraud_or_abuse',
                'type' => 'restriction',
            ],
        ],
        'enforcement_status' => 'unrestricted',
        'external_user_details' => [
            'account_status' => 'active',
            'country' => 'US',
            'email_hash' => null,
            'entity_type' => 'business',
            'name_hash' => null,
            'onboarded_at' => '2024-11-02T08:15:00Z',
            'reference_id' => 'user_12345',
        ],
        'metadata' => [],
        'name' => 'Example User',
        'programs' => [
            'cyber' => [
                'requirements' => [
                    'data_retention' => true,
                    'human_review' => true,
                ],
                'status' => 'active',
                'tiers' => [
                    'a' => ['status' => 'inactive'],
                    'b' => ['status' => 'inactive'],
                    'c' => ['status' => 'inactive'],
                ],
            ],
            'efs' => [
                'features' => [
                    'data_retention_exemption' => ['status' => 'inactive'],
                    'cmek' => ['status' => 'active'],
                    'storage' => ['status' => 'inactive'],
                ],
                'status' => 'active',
            ],
        ],
        'type' => 'user_profile',
        'updated_at' => '2026-03-15T10:00:00Z',
    ];
}
