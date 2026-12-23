<?php

declare(strict_types=1);

/**
 * The user profiles reference's examples as JSON text, by operation.
 *
 * https://platform.claude.com/docs/en/api/user_profiles
 *
 * @return array<string, string>
 */
function userProfilesDocsExamples(): array
{
    $profile = '{"id":"uprof_011CZkZCu8hGbp5mYRQgUmz9","access_type":"application","created_at":"2026-03-15T10:00:00Z","enforcement_actions":[{"id":"enac_011CZkZCu8hGbp5mYRQgUmz9","action":"verify","expires_at":null,"opened_at":"2026-10-02T19:30:00Z","reason":"fraud_or_abuse","type":"restriction"}],"enforcement_status":"unrestricted","external_user_details":{"account_status":"active","country":"US","email_hash":null,"entity_type":"business","name_hash":null,"onboarded_at":"2024-11-02T08:15:00Z","reference_id":"user_12345"},"metadata":{},"name":"Example User","programs":{"cyber":{"requirements":{"data_retention":true,"human_review":true},"status":"active","tiers":{"a":{"status":"inactive"},"b":{"status":"inactive"},"c":{"status":"inactive"}}},"efs":{"features":{"data_retention_exemption":{"status":"inactive"},"cmek":{"status":"active"},"storage":{"status":"inactive"}},"status":"active"}},"type":"user_profile","updated_at":"2026-03-15T10:00:00Z"}';
    $listed = '{"id":"uprof_011CZkZCu8hGbp5mYRQgUmz9","access_type":"application","created_at":"2026-03-15T10:00:00Z","enforcement_actions":[{"id":"enac_011CZkZCu8hGbp5mYRQgUmz9","action":"verify","expires_at":null,"opened_at":"2026-10-02T19:30:00Z","reason":"fraud_or_abuse","type":"restriction"}],"enforcement_status":"unrestricted","external_user_details":{"account_status":"active","country":"US","email_hash":null,"entity_type":"business","name_hash":null,"onboarded_at":"2024-11-02T08:15:00Z","reference_id":"user_12345"},"metadata":{},"name":"Example User","programs":{"cyber":{"requirements":{"data_retention":true,"human_review":true},"status":"active","tiers":{}},"efs":{"features":{"data_retention_exemption":{"status":"inactive"},"cmek":{"status":"active"},"storage":{"status":"inactive"}},"status":"active"}},"type":"user_profile","updated_at":"2026-03-15T10:00:00Z"}';

    return [
        'profile' => $profile,
        'profile list' => '{"data":['.$listed.'],"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo="}',
        'deleted profile' => '{"id":"uprof_011CZkZCu8hGbp5mYRQgUmz9","type":"user_profile_deleted","user_profile_id":"uprof_011CZkZCu8hGbp5mYRQgUmz9"}',
        'action URL' => '{"expires_at":"2026-03-15T10:15:00Z","type":"user_profile_action_url","url":"https://platform.claude.com/user-profiles/enrollment/M3J0bGJxZ2ppMnptbnB1"}',
        'enrollment URL' => '{"expires_at":"2026-03-15T10:15:00Z","type":"enrollment_url","url":"https://platform.claude.com/user-profiles/enrollment/M3J0bGJxZ2ppMnptbnB1"}',
    ];
}

/**
 * The profile the user profiles guide creates, as a legacy `user-profiles-` beta leaves it: without `access_type`,
 * `external_user_details`, `programs` and the enforcement fields. Composed from the guide's response.
 *
 * https://platform.claude.com/docs/en/manage-claude/user-profiles#create-a-profile-for-each-end-customer
 *
 * @return array<string, mixed>
 */
function userProfileLegacyShape(): array
{
    return [
        'type' => 'user_profile',
        'id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9',
        'name' => 'Acme Analytics, Inc.',
        'metadata' => [],
        'created_at' => '2026-03-15T10:00:00Z',
        'updated_at' => '2026-03-15T10:00:00Z',
    ];
}
