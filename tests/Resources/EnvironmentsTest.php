<?php

declare(strict_types=1);

use Anthropic\Resources\Environments;
use Anthropic\Responses\Environments\DeletedEnvironmentResponse;
use Anthropic\Responses\Environments\EnvironmentListResponse;
use Anthropic\Responses\Environments\EnvironmentResponse;
use Anthropic\Testing\ClientFake;

const ENVIRONMENT_ID = 'env_011CZkZ9X2dpNyB7HsEFoRfW';

test('an environment is created with the reference\'s request, under the beta', function () {
    $history = [];
    $client = historyClient($history, managedAgentsDocsExamples()['environment']);

    $environment = $client->environments()->create([
        'name' => 'python-data-analysis',
        'config' => [
            'type' => 'cloud',
            'networking' => ['type' => 'limited', 'allow_package_managers' => true, 'allowed_hosts' => ['api.example.com']],
            'packages' => ['pip' => ['pandas', 'numpy']],
        ],
        'description' => 'Python environment with data-analysis packages.',
    ]);

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/environments')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01')
        ->and((string) sentRequest($history)->getBody())->toBe('{"name":"python-data-analysis","config":{"type":"cloud","networking":{"type":"limited","allow_package_managers":true,"allowed_hosts":["api.example.com"]},"packages":{"pip":["pandas","numpy"]}},"description":"Python environment with data-analysis packages."}')
        ->and($environment)->toBeInstanceOf(EnvironmentResponse::class)
        ->id->toBe(ENVIRONMENT_ID)
        ->type->toBe('environment')
        ->name->toBe('python-data-analysis')
        ->description->toBe('Python environment with data-analysis packages.')
        ->metadata->toBe([])
        ->scope->toBe('organization')
        ->createdAt->toBe('2026-03-15T10:00:00Z')
        ->updatedAt->toBe('2026-03-15T10:00:00Z')
        ->archivedAt->toBeNull()
        ->and($environment->config['networking']['allowed_hosts'] ?? null)->toBe(['api.example.com'])
        ->and($environment->config['packages']['pip'] ?? null)->toBe(['pandas', 'numpy']);
});

test('an environment is retrieved, updated, archived, deleted and listed', function () {
    $history = [];
    $environment = managedAgentsDocsExamples()['environment'];
    $last = '{"data":['.$environment.'],"next_page":null}';
    $client = historyClient($history, $environment, $environment, $environment, managedAgentsDocsExamples()['deleted environment'], managedAgentsDocsExamples()['environment list'], $last);

    $read = $client->environments()->retrieve(ENVIRONMENT_ID);
    // what was read goes back as it came, with a map PHP can only write as [] an object
    $client->environments()->update(ENVIRONMENT_ID, ['config' => [...$read->config, 'packages' => []], 'metadata' => $read->metadata]);
    $client->environments()->archive(ENVIRONMENT_ID);
    $deleted = $client->environments()->delete(ENVIRONMENT_ID);
    $walked = iterator_to_array($client->environments()->iterate(['include_archived' => true]), false);

    expect(array_map(fn (array $entry): string => $entry['request']->getMethod().' '.$entry['request']->getUri()->getPath(), $history))->toBe([
        'GET /v1/environments/'.ENVIRONMENT_ID,
        'POST /v1/environments/'.ENVIRONMENT_ID,
        'POST /v1/environments/'.ENVIRONMENT_ID.'/archive',
        'DELETE /v1/environments/'.ENVIRONMENT_ID,
        'GET /v1/environments',
        'GET /v1/environments',
    ])
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{"config":{"networking":{"allow_mcp_servers":false,"allow_package_managers":true,"allowed_hosts":["api.example.com"],"type":"limited"},"packages":{},"type":"cloud"},"metadata":{}}')
        ->and($deleted)->toBeInstanceOf(DeletedEnvironmentResponse::class)
        ->type->toBe('environment_deleted')
        ->environmentId->toBe(ENVIRONMENT_ID)
        ->and($walked)->toHaveCount(2)
        ->and(sentRequest($history, 5)->getUri()->getQuery())->toBe('include_archived=true&page=page_MjAyNS0wNS0xNFQwMDowMDowMFo%3D');

    foreach (array_keys($history) as $index) {
        expect(sentRequest($history, $index)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01');
    }
});

test('the fake records environments', function () {
    $fake = new ClientFake;

    $fake->environments()->create(['name' => 'python-dev']);
    $page = $fake->environments()->list();
    $fake->environments()->retrieve(ENVIRONMENT_ID);
    $fake->environments()->update(ENVIRONMENT_ID, ['description' => null]);
    $fake->environments()->archive(ENVIRONMENT_ID);
    $deleted = $fake->environments()->delete(ENVIRONMENT_ID);

    expect($page)->toBeInstanceOf(EnvironmentListResponse::class)
        ->nextPage->toBeNull()
        ->and($deleted->environmentId)->toBe(ENVIRONMENT_ID)
        ->and(DeletedEnvironmentResponse::fake(['id' => 'env_1'])->environmentId)->toBe('env_1')
        ->and(iterator_to_array($fake->environments()->iterate()))->toHaveCount(1);

    $fake->assertSent(Environments::class, fn (string $method, mixed $parameters = null): bool => $method === 'create' && $parameters === ['name' => 'python-dev']);
    $fake->assertSent(Environments::class, 7);
});
