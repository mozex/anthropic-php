<?php

declare(strict_types=1);

use Anthropic\Resources\SessionResources;
use Anthropic\Resources\Sessions;
use Anthropic\Responses\Sessions\DeletedSessionResourceResponse;
use Anthropic\Responses\Sessions\DeletedSessionResponse;
use Anthropic\Responses\Sessions\SessionAgent;
use Anthropic\Responses\Sessions\SessionListResponse;
use Anthropic\Responses\Sessions\SessionResourceListResponse;
use Anthropic\Responses\Sessions\SessionResourceResponse;
use Anthropic\Responses\Sessions\SessionResponse;
use Anthropic\Testing\ClientFake;

const SESSION_ID = 'sesn_011CZkZAtmR3yMPDzynEDxu7';
const SESSION_FILE_ID = 'sesrsc_011CZkZBJq5dWxk9fVLNcPht';

test('a session is created with the reference\'s request, under the beta', function () {
    $history = [];
    $client = historyClient($history, managedAgentsDocsExamples()['session']);

    $session = $client->sessions()->create([
        'agent' => 'agent_011CZkYpogX7uDKUyvBTophP',
        'environment_id' => 'env_011CZkZ9X2dpNyB7HsEFoRfW',
        'initial_events' => [['content' => [['text' => 'Where is my order #1234?', 'type' => 'text']], 'type' => 'user.message']],
        'title' => 'Order #1234 inquiry',
    ]);

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/sessions')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01')
        ->and((string) sentRequest($history)->getBody())->toBe('{"agent":"agent_011CZkYpogX7uDKUyvBTophP","environment_id":"env_011CZkZ9X2dpNyB7HsEFoRfW","initial_events":[{"content":[{"text":"Where is my order #1234?","type":"text"}],"type":"user.message"}],"title":"Order #1234 inquiry"}')
        ->and($session)->toBeInstanceOf(SessionResponse::class)
        ->id->toBe(SESSION_ID)
        ->type->toBe('session')
        ->status->toBe('idle')
        ->title->toBe('Order #1234 inquiry')
        ->environmentId->toBe('env_011CZkZ9X2dpNyB7HsEFoRfW')
        ->asyncTools->toBe('disabled')
        ->budget->toBeNull()
        ->vaultIds->toBe(['vlt_011CZkZDLs7fYzm1hXNPeRjv'])
        ->metadata->toBe([])
        ->deploymentId->toBe('deployment_id')
        ->createdAt->toBe('2026-03-15T10:00:00Z')
        ->updatedAt->toBe('2026-03-15T10:00:00Z')
        ->archivedAt->toBeNull()
        ->and($session->agent)->toBeInstanceOf(SessionAgent::class)
        ->id->toBe('agent_011CZkYpogX7uDKUyvBTophP')
        ->type->toBe('agent')
        ->name->toBe('My First Agent')
        ->version->toBe(1)
        ->description->toBe('A general-purpose starter agent.')
        ->multiagent->toBeNull()
        ->executionIdentity->toBe(['type' => 'service_account'])
        ->and($session->agent->system)->toStartWith('You are a general-purpose agent')
        ->and($session->agent->skills)->toHaveCount(2)
        ->and($session->agent->mcpServers[0]['name'])->toBe('example-mcp')
        ->and($session->agent->model->id)->toBe('claude-opus-5-5')
        ->and($session->usage)
        ->inputTokens->toBe(0)
        ->outputTokens->toBe(0)
        ->cacheReadInputTokens->toBe(0)
        ->activeSeconds->toBe(0)
        ->and($session->usage?->cacheCreation?->ephemeral1hInputTokens)->toBe(0)
        ->and($session->usage?->cacheCreation?->ephemeral5mInputTokens)->toBe(0)
        ->and($session->usage?->serverToolUse?->webSearchRequests)->toBe(3)
        ->and($session->usage?->serverToolUse?->webFetchRequests)->toBe(0)
        ->and($session->usage?->listCost?->amount)->toBe('2500')
        ->and($session->usage?->listCost?->currency)->toBe('USD')
        ->and($session->stats)
        ->activeSeconds->toBe(0)
        ->durationSeconds->toBe(0)
        ->and($session->outcomeEvaluations[0])
        ->type->toBe('outcome_evaluation')
        ->outcomeId->toBe('outc_011CZkZRSw2kEfs6ncTVmjxP')
        ->description->toBe('Produce a 2-page summary as summary.md')
        ->iteration->toBe(0)
        ->result->toBe('satisfied')
        ->explanation->toBe('All five sections present with inline citations.')
        ->completedAt->toBe('2026-03-15T10:02:31Z')
        ->and($session->resources[0]->fileId)->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->and($session->resources[1]->checkout)->toBe(['name' => 'main', 'type' => 'branch']);
});

test('a budget keeps its amount as text', function () {
    $history = [];
    $session = json_encode([...json_decode(managedAgentsDocsExamples()['session'], true), 'budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => '125', 'currency' => 'USD']]]);
    $client = historyClient($history, $session);

    $budget = $client->sessions()->update(SESSION_ID, ['budget' => null])->budget;

    expect((string) sentRequest($history)->getBody())->toBe('{"budget":null}')
        ->and($budget?->type)->toBe('limit')
        ->and($budget?->maxListCost->amount)->toBe('125')
        ->and($budget?->maxListCost->currency)->toBe('USD');
});

test('a session is retrieved, updated, archived, deleted and listed, back a page too', function () {
    $history = [];
    $session = managedAgentsDocsExamples()['session'];
    $client = historyClient($history, $session, $session, $session, managedAgentsDocsExamples()['deleted session'], managedAgentsDocsExamples()['session list']);

    $client->sessions()->retrieve(SESSION_ID);
    $client->sessions()->update(SESSION_ID, ['title' => 'Order #1234 inquiry', 'metadata' => []]);
    $client->sessions()->archive(SESSION_ID);
    $deleted = $client->sessions()->delete(SESSION_ID);
    $page = $client->sessions()->list(['agent_id' => 'agent_011CZkYpogX7uDKUyvBTophP', 'statuses' => ['idle', 'running'], 'order' => 'asc']);

    expect(array_map(fn (array $entry): string => $entry['request']->getMethod().' '.$entry['request']->getUri()->getPath(), $history))->toBe([
        'GET /v1/sessions/'.SESSION_ID,
        'POST /v1/sessions/'.SESSION_ID,
        'POST /v1/sessions/'.SESSION_ID.'/archive',
        'DELETE /v1/sessions/'.SESSION_ID,
        'GET /v1/sessions',
    ])
        ->and((string) sentRequest($history, 1)->getBody())->toBe('{"title":"Order #1234 inquiry","metadata":{}}')
        ->and($deleted)->toBeInstanceOf(DeletedSessionResponse::class)
        ->type->toBe('session_deleted')
        ->sessionId->toBe(SESSION_ID)
        ->and(urldecode(sentRequest($history, 4)->getUri()->getQuery()))->toBe('agent_id=agent_011CZkYpogX7uDKUyvBTophP&statuses[]=idle&statuses[]=running&order=asc')
        ->and($page)->toBeInstanceOf(SessionListResponse::class)
        ->nextPage->toBe('page_MjAyNS0wNS0xNFQwMDowMDowMFo=')
        ->prevPage->toBe('page_MjAyNS0wNS0xM1QwMDowMDowMFo=')
        ->and($page->data[0]->id)->toBe(SESSION_ID);

    foreach (array_keys($history) as $index) {
        expect(sentRequest($history, $index)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01');
    }
});

test('sessions are walked page by page, the order and the filters carried over', function () {
    $history = [];
    $session = managedAgentsDocsExamples()['session'];
    $client = historyClient($history, managedAgentsDocsExamples()['session list'], '{"data":['.$session.'],"prev_page":"page_MjAyNS0wNS0xM1QwMDowMDowMFo="}');

    expect(iterator_to_array($client->sessions()->iterate(['order' => 'asc', 'statuses' => ['idle']]), false))->toHaveCount(2)
        ->and($history)->toHaveCount(2)
        ->and(urldecode(sentRequest($history, 1)->getUri()->getQuery()))->toBe('order=asc&statuses[]=idle&page=page_MjAyNS0wNS0xNFQwMDowMDowMFo=');
});

test('the tools of a session\'s agent go back with their empty objects, on an update and as overrides', function () {
    $history = [];
    $session = json_decode(managedAgentsDocsExamples()['session'], true);
    $session['agent']['tools'] = json_decode(managedAgentsCustomToolAgent(), true)['tools'];
    $client = historyClient($history, (string) json_encode($session), managedAgentsDocsExamples()['session'], managedAgentsDocsExamples()['session']);
    $sent = json_encode(json_decode(managedAgentsCustomToolAgent())->tools);

    $tools = $client->sessions()->retrieve(SESSION_ID)->agent->tools;
    $client->sessions()->update(SESSION_ID, ['agent' => ['tools' => $tools]]);
    $client->sessions()->create(['agent' => ['type' => 'agent_with_overrides', 'id' => 'agent_1', 'system' => null, 'tools' => $tools], 'environment_id' => 'env_1']);

    expect((string) sentRequest($history, 1)->getBody())->toBe('{"agent":{"tools":'.$sent.'}}')
        ->and((string) sentRequest($history, 2)->getBody())->toBe('{"agent":{"type":"agent_with_overrides","id":"agent_1","system":null,"tools":'.$sent.'},"environment_id":"env_1"}');
});

test('a file is mounted, read, listed and removed, and a repository\'s token replaced', function () {
    $history = [];
    $examples = managedAgentsDocsExamples();
    $client = historyClient($history, $examples['file resource'], $examples['repository resource'], $examples['repository resource'], $examples['deleted resource'], $examples['resource list'], '{"data":['.$examples['file resource'].']}');
    $resources = $client->sessions()->resources();

    $file = $resources->add(SESSION_ID, ['file_id' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'type' => 'file', 'mount_path' => '/uploads/receipt.pdf']);
    $repository = $resources->retrieve(SESSION_ID, 'sesrsc_011CZkZCKr6eXym1gWMPdQiu');
    $resources->update(SESSION_ID, 'sesrsc_011CZkZCKr6eXym1gWMPdQiu', ['authorization_token' => 'ghp_exampletoken']);
    $deleted = $resources->delete(SESSION_ID, SESSION_FILE_ID);
    $walked = iterator_to_array($resources->iterate(SESSION_ID), false);

    $root = '/v1/sessions/'.SESSION_ID.'/resources';

    expect(array_map(fn (array $entry): string => $entry['request']->getMethod().' '.$entry['request']->getUri()->getPath(), $history))->toBe([
        "POST {$root}",
        "GET {$root}/sesrsc_011CZkZCKr6eXym1gWMPdQiu",
        "POST {$root}/sesrsc_011CZkZCKr6eXym1gWMPdQiu",
        "DELETE {$root}/".SESSION_FILE_ID,
        "GET {$root}",
        "GET {$root}",
    ])
        ->and((string) sentRequest($history)->getBody())->toBe('{"file_id":"file_011CNha8iCJcU1wXNR6q4V8w","type":"file","mount_path":"\\/uploads\\/receipt.pdf"}')
        ->and((string) sentRequest($history, 2)->getBody())->toBe('{"authorization_token":"ghp_exampletoken"}')
        ->and($file)->toBeInstanceOf(SessionResourceResponse::class)
        ->type->toBe('file')
        ->id->toBe(SESSION_FILE_ID)
        ->fileId->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->mountPath->toBe('/uploads/receipt.pdf')
        ->url->toBeNull()
        ->checkout->toBeNull()
        ->memoryStoreId->toBeNull()
        ->createdAt->toBe('2026-03-15T10:00:00Z')
        ->updatedAt->toBe('2026-03-15T10:00:00Z')
        ->and($repository)
        ->type->toBe('github_repository')
        ->url->toBe('https://github.com/example-org/example-repo')
        ->fileId->toBeNull()
        ->and($deleted)->toBeInstanceOf(DeletedSessionResourceResponse::class)
        ->sessionResourceId->toBe(SESSION_FILE_ID)
        ->and($walked)->toHaveCount(3);

    foreach (array_keys($history) as $index) {
        expect(sentRequest($history, $index)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01');
    }
});

test('a memory store has no ID of its own', function () {
    $store = SessionResourceResponse::from(managedAgentsComposedShapes()['memory store'][1], meta());

    expect($store)
        ->id->toBeNull()
        ->memoryStoreId->toBe('memstore_011CZkZDLs7fYzm1hXNPeRjv')
        ->access->toBe('read_only')
        ->name->toBe('Team')
        ->description->toBe('What the team decided.')
        ->instructions->toBeNull()
        ->mountPath->toBe('/mnt/memory/team')
        ->createdAt->toBeNull();
});

test('the fake records sessions and what they have mounted', function () {
    $fake = new ClientFake([SessionResponse::fake(['status' => 'running'])]);

    $session = $fake->sessions()->create(['agent' => 'agent_1', 'environment_id' => 'env_1']);

    expect($session->status)->toBe('running')
        ->and(DeletedSessionResourceResponse::fake(['id' => 'sesrsc_1'])->sessionResourceId)->toBe('sesrsc_1')
        ->and(SessionResourceListResponse::fake()->nextPage)->toBeNull();

    $fake = new ClientFake;
    $fake->sessions()->retrieve('sesn_1');
    $fake->sessions()->update('sesn_1', ['title' => null]);
    $fake->sessions()->archive('sesn_1');
    $fake->sessions()->delete('sesn_1');
    $fake->sessions()->resources()->add('sesn_1', ['type' => 'file', 'file_id' => 'file_1']);
    $fake->sessions()->resources()->retrieve('sesn_1', 'sesrsc_1');
    $fake->sessions()->resources()->update('sesn_1', 'sesrsc_1', ['authorization_token' => 'ghp_exampletoken']);
    $fake->sessions()->resources()->delete('sesn_1', 'sesrsc_1');

    expect(iterator_to_array($fake->sessions()->iterate()))->toHaveCount(1)
        ->and(iterator_to_array($fake->sessions()->resources()->iterate('sesn_1')))->toHaveCount(2);

    $fake->assertSent(Sessions::class, 5);
    $fake->assertSent(SessionResources::class, 5);
    $fake->assertSent(SessionResources::class, fn (string $method, mixed $sessionId = null, mixed $parameters = null): bool => $method === 'add' && $sessionId === 'sesn_1' && is_array($parameters) && $parameters['file_id'] === 'file_1');
});
