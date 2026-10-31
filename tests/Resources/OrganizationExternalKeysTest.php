<?php

declare(strict_types=1);

use Anthropic\Resources\Organization\ExternalKeys;
use Anthropic\Responses\Organization\DeletedExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyAttachment;
use Anthropic\Responses\Organization\ExternalKeyListResponse;
use Anthropic\Responses\Organization\ExternalKeyProviderConfig;
use Anthropic\Responses\Organization\ExternalKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyValidationResponse;
use Anthropic\Testing\ClientFake;

test('external keys are created, listed, walked page by page, retrieved, updated, validated and deleted', function () {
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['external key'],
        organizationDocsExamples()['external key'],
        organizationDocsExamples()['external key list'],
        organizationDocsExamples()['external key list'],
        organizationLastCursorPage('external key list'),
        organizationDocsExamples()['external key'],
        organizationDocsExamples()['external key'],
        organizationDocsExamples()['external key'],
        organizationDocsExamples()['external key validation (guide)'],
        organizationDocsExamples()['external key validation'],
        organizationDocsExamples()['deleted external key'],
    );
    $externalKeys = $client->organization()->externalKeys();

    // the reference's create, then the CMEK guide's
    $created = $externalKeys->create([
        'provider_config' => ['kms_arn' => 'arn:aws:kms:us-east-1:111122223333:key/abcd1234-5678-90ab-cdef-000011112222', 'type' => 'aws'],
        'user_profile_id' => 'uprof_01SDCCSbTxrXDpWc1phhtcfK',
    ]);
    $externalKeys->create([
        'display_name' => '<friendly-name>',
        'geo' => 'us',
        'provider_config' => ['type' => 'aws', 'kms_arn' => '<key-arn-from-create-key-step>'],
    ]);
    $page = $externalKeys->list(['limit' => 10]);
    $walked = iterator_to_array($externalKeys->iterate(), false);
    $externalKey = $externalKeys->retrieve('ekey_01SDCCSbTxrXDpWc1phhtcfK');
    // the reference's update, then a new name
    $updated = $externalKeys->update('ekey_01SDCCSbTxrXDpWc1phhtcfK', []);
    $externalKeys->update('ekey_01SDCCSbTxrXDpWc1phhtcfK', ['display_name' => 'prod-us-key']);
    // the CMEK guide's validation, then the reference's
    $valid = $externalKeys->validate('ekey_01SDCCSbTxrXDpWc1phhtcfK');
    $invalid = $externalKeys->validate('ekey_01SDCCSbTxrXDpWc1phhtcfK');
    $deleted = $externalKeys->delete('ekey_01AbCdEfGhIjKlMnOpQrStUv');

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/organizations/external_keys')
        ->and((string) sentRequest($history)->getBody())->toBe('{"provider_config":{"kms_arn":"arn:aws:kms:us-east-1:111122223333:key\/abcd1234-5678-90ab-cdef-000011112222","type":"aws"},"user_profile_id":"uprof_01SDCCSbTxrXDpWc1phhtcfK"}')
        ->and($created)->toBeInstanceOf(ExternalKeyResponse::class)
        ->id->toBe('ekey_01SDCCSbTxrXDpWc1phhtcfK')
        ->type->toBe('external_key')
        ->displayName->toBe('prod-us-key')
        ->geo->toBe('us')
        ->userProfileId->toBe('uprof_01SDCCSbTxrXDpWc1phhtcfK')
        ->createdAt->toBe('2024-10-30T23:58:27.427722Z')
        ->updatedAt->toBe('2024-10-30T23:58:27.427722Z')
        ->and($created->attachment)->toBeInstanceOf(ExternalKeyAttachment::class)
        ->type->toBe('attached')
        ->and($created->providerConfig)->toBeInstanceOf(ExternalKeyProviderConfig::class)
        ->type->toBe('aws')
        ->kmsArn->toBe('arn:aws:kms:us-east-1:111122223333:key/abcd1234-5678-90ab-cdef-000011112222')
        ->region->toBe('us-east-1')
        ->roleArn->toBe('arn:aws:iam::111122223333:role/anthropic-cmek')
        ->keyName->toBeNull()
        ->vaultUri->toBeNull()
        ->tenantId->toBeNull()
        ->clientId->toBeNull()
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{"display_name":"<friendly-name>","geo":"us","provider_config":{"type":"aws","kms_arn":"<key-arn-from-create-key-step>"}}')
        ->and(sentRequest($history, 2)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 2)->getUri()->getPath())->toBe('/v1/organizations/external_keys')
        ->and(sentRequest($history, 2)->getUri()->getQuery())->toBe('limit=10')
        ->and($page)->toBeInstanceOf(ExternalKeyListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0])->toBeInstanceOf(ExternalKeyResponse::class)
        ->and($walked)->toHaveCount(2)
        ->each->toBeInstanceOf(ExternalKeyResponse::class)
        ->and(sentRequest($history, 3)->getUri()->getQuery())->toBe('')
        ->and(sentRequest($history, 4)->getUri()->getQuery())->toBe('page=next_page')
        ->and(sentRequest($history, 5)->getMethod())->toBe('GET')
        ->and(sentRequest($history, 5)->getUri()->getPath())->toBe('/v1/organizations/external_keys/ekey_01SDCCSbTxrXDpWc1phhtcfK')
        ->and($externalKey->id)->toBe('ekey_01SDCCSbTxrXDpWc1phhtcfK')
        ->and(sentRequest($history, 6)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 6)->getUri()->getPath())->toBe('/v1/organizations/external_keys/ekey_01SDCCSbTxrXDpWc1phhtcfK')
        // no parameters go as an empty object, as the reference's example sends them
        ->and((string) sentRequest($history, 6)->getBody())->toBe('{}')
        ->and($updated)->toBeInstanceOf(ExternalKeyResponse::class)
        ->and((string) sentRequest($history, 7)->getBody())->toBe('{"display_name":"prod-us-key"}')
        ->and(sentRequest($history, 8)->getMethod())->toBe('POST')
        ->and(sentRequest($history, 8)->getUri()->getPath())->toBe('/v1/organizations/external_keys/ekey_01SDCCSbTxrXDpWc1phhtcfK/validate')
        ->and((string) sentRequest($history, 8)->getBody())->toBe('{}')
        ->and($valid)->toBeInstanceOf(ExternalKeyValidationResponse::class)
        ->type->toBe('external_key_validation')
        ->status->toBe('success')
        ->error->toBeNull()
        ->and($invalid)
        ->status->toBe('failure')
        ->error->toBe('error')
        ->and(sentRequest($history, 10)->getMethod())->toBe('DELETE')
        ->and(sentRequest($history, 10)->getUri()->getPath())->toBe('/v1/organizations/external_keys/ekey_01AbCdEfGhIjKlMnOpQrStUv')
        ->and($deleted)->toBeInstanceOf(DeletedExternalKeyResponse::class)
        ->id->toBe('ekey_01AbCdEfGhIjKlMnOpQrStUv')
        ->type->toBe('external_key_deleted');
});

test('an external key named by its KMS key ARN, as Claude Platform on AWS names it, goes into the path encoded', function () {
    $arn = 'arn:aws:kms:us-east-1:111122223333:key/abcd1234-5678-90ab-cdef-000011112222';
    $encoded = 'arn%3Aaws%3Akms%3Aus-east-1%3A111122223333%3Akey%2Fabcd1234-5678-90ab-cdef-000011112222';
    $history = [];
    $client = historyClient(
        $history,
        organizationDocsExamples()['external key'],
        organizationDocsExamples()['external key'],
        organizationDocsExamples()['external key validation'],
        organizationDocsExamples()['deleted external key'],
    );

    $client->organization()->externalKeys()->retrieve($arn);
    $client->organization()->externalKeys()->update($arn, ['display_name' => 'prod-us-key']);
    $client->organization()->externalKeys()->validate($arn);
    $client->organization()->externalKeys()->delete($arn);

    expect(sentRequest($history)->getUri()->getPath())->toBe("/v1/organizations/external_keys/{$encoded}")
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe("/v1/organizations/external_keys/{$encoded}")
        ->and(sentRequest($history, 2)->getUri()->getPath())->toBe("/v1/organizations/external_keys/{$encoded}/validate")
        ->and(sentRequest($history, 3)->getUri()->getPath())->toBe("/v1/organizations/external_keys/{$encoded}");
});

test('a Google Cloud key nothing uses and an Azure key with no name read as sent and gain no key', function () {
    $google = ExternalKeyResponse::from(externalKeyComposedShapes()['Google Cloud'], meta());
    $azure = ExternalKeyResponse::from(externalKeyComposedShapes()['Azure'], meta());

    expect($google)
        ->userProfileId->toBeNull()
        ->toArray()->toBe(externalKeyComposedShapes()['Google Cloud'])
        ->and($google->attachment->type)->toBe('unattached')
        ->and($google->providerConfig)
        ->type->toBe('gcp')
        ->keyName->toBe('projects/<your-project-id>/locations/<region>/keyRings/<your-keyring-name>/cryptoKeys/<your-key-name>')
        ->kmsArn->toBeNull()
        ->region->toBeNull()
        ->and($azure)
        ->displayName->toBeNull()
        ->toArray()->toBe(externalKeyComposedShapes()['Azure'])
        ->and($azure->providerConfig)
        ->type->toBe('azure')
        ->vaultUri->toBe('https://<your-vault-name>.vault.azure.net/')
        ->keyName->toBe('<your-key-name>')
        ->tenantId->toBe('<your-tenant-id>')
        ->clientId->toBeNull();
});

test('the fake answers every external key call with the reference\'s examples, recorded under the resource', function () {
    $fake = new ClientFake;
    $externalKeys = $fake->organization()->externalKeys();

    $created = $externalKeys->create(['provider_config' => ['type' => 'gcp', 'key_name' => 'projects/<your-project-id>/locations/<region>/keyRings/<your-keyring-name>/cryptoKeys/<your-key-name>']]);
    $page = $externalKeys->list(['limit' => 10]);
    $all = iterator_to_array($externalKeys->iterate(), false);
    $retrieved = $externalKeys->retrieve('ekey_01SDCCSbTxrXDpWc1phhtcfK');
    $updated = $externalKeys->update('ekey_01SDCCSbTxrXDpWc1phhtcfK', ['display_name' => 'prod-us-key']);
    $validation = $externalKeys->validate('arn:aws:kms:us-east-1:111122223333:key/abcd1234-5678-90ab-cdef-000011112222');
    $deleted = $externalKeys->delete('ekey_01AbCdEfGhIjKlMnOpQrStUv');

    expect($created->providerConfig->kmsArn)->toBe('arn:aws:kms:us-east-1:111122223333:key/abcd1234-5678-90ab-cdef-000011112222')
        ->and($page)->toBeInstanceOf(ExternalKeyListResponse::class)
        ->nextPage->toBeNull()
        ->and($all)->toHaveCount(1)
        ->and($retrieved->attachment->type)->toBe('attached')
        ->and($updated->displayName)->toBe('prod-us-key')
        ->and($validation->status)->toBe('failure')
        ->and($deleted->type)->toBe('external_key_deleted');

    $fake->assertSent(ExternalKeys::class, fn (string $method, mixed ...$args): bool => $method === 'list' && $args === [['limit' => 10]]);
    $fake->assertSent(ExternalKeys::class, fn (string $method, mixed ...$args): bool => $method === 'update' && $args === ['ekey_01SDCCSbTxrXDpWc1phhtcfK', ['display_name' => 'prod-us-key']]);
    // the fake records an ARN as given, never encoded
    $fake->assertSent(ExternalKeys::class, fn (string $method, mixed ...$args): bool => $method === 'validate' && $args === ['arn:aws:kms:us-east-1:111122223333:key/abcd1234-5678-90ab-cdef-000011112222']);
    $fake->assertSent(ExternalKeys::class, fn (string $method, mixed ...$args): bool => $method === 'delete' && $args === ['ekey_01AbCdEfGhIjKlMnOpQrStUv']);
    $externalKeys->assertSent(7);
});
