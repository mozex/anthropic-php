<?php

declare(strict_types=1);

use Anthropic\Resources\Agents;
use Anthropic\Resources\AgentVersions;
use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Agents\AgentModel;
use Anthropic\Responses\Agents\AgentResponse;
use Anthropic\Testing\ClientFake;

const AGENT_ID = 'agent_011CZkYpogX7uDKUyvBTophP';

test('an agent is created with the reference\'s request, under the beta', function () {
    $history = [];
    $client = historyClient($history, managedAgentsDocsExamples()['agent']);

    $agent = $client->agents()->create([
        'model' => ['id' => 'claude-opus-5-5', 'effort' => 'high', 'speed' => 'standard'],
        'name' => 'My First Agent',
        'description' => 'A general-purpose starter agent.',
        'metadata' => ['foo' => 'bar'],
        'multiagent' => ['type' => 'multiagent_20261001', 'workflows' => ['type' => 'enabled']],
        'system' => 'You are a general-purpose agent.',
        'tools' => [['type' => 'agent_toolset_20260401']],
    ]);

    expect(sentRequest($history)->getMethod())->toBe('POST')
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/agents')
        ->and(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01')
        ->and((string) sentRequest($history)->getBody())->toBe('{"model":{"id":"claude-opus-5-5","effort":"high","speed":"standard"},"name":"My First Agent","description":"A general-purpose starter agent.","metadata":{"foo":"bar"},"multiagent":{"type":"multiagent_20261001","workflows":{"type":"enabled"}},"system":"You are a general-purpose agent.","tools":[{"type":"agent_toolset_20260401"}]}')
        ->and($agent)->toBeInstanceOf(AgentResponse::class)
        ->id->toBe(AGENT_ID)
        ->type->toBe('agent')
        ->name->toBe('My First Agent')
        ->version->toBe(1)
        ->description->toBe('A general-purpose starter agent.')
        ->mcpServers->toBe([['name' => 'example-mcp', 'type' => 'url', 'url' => 'https://example-server.modelcontextprotocol.io/sse']])
        ->multiagent->toBeNull()
        ->executionIdentity->toBe(['type' => 'service_account'])
        ->metadata->toBe(['foo' => 'bar'])
        ->createdAt->toBe('2026-03-15T10:00:00Z')
        ->updatedAt->toBe('2026-03-15T10:00:00Z')
        ->archivedAt->toBeNull()
        ->and($agent->system)->toStartWith('You are a general-purpose agent')
        ->and($agent->skills[1])->toBe(['skill_id' => 'skill_011CZkZFNu9hAbo3jZPRgTmx', 'type' => 'custom', 'version' => '2'])
        ->and($agent->tools[0]['type'])->toBe('agent_toolset_20260401')
        ->and($agent->model)->toBeInstanceOf(AgentModel::class)
        ->id->toBe('claude-opus-5-5')
        ->effort->toBe('low')
        ->speed->toBe('standard')
        ->inferenceGeo->toBe('inference_geo');
});

test('the guide\'s answer, which leaves out what an agent has by default, builds with nulls', function () {
    $history = [];
    $agent = historyClient($history, managedAgentsDocsExamples()['agent (guide)'])->agents()->retrieve('agent_01HqR2k7vXbZ9mNpL3wYcT8f');

    expect($agent)
        ->description->toBeNull()
        ->executionIdentity->toBeNull()
        ->metadata->toBe([])
        ->and($agent->model)
        ->effort->toBe('medium')
        ->inferenceGeo->toBeNull();
});

test('an agent is retrieved, at a version too, updated, archived and listed', function () {
    $history = [];
    $agent = managedAgentsDocsExamples()['agent'];
    $client = historyClient($history, $agent, $agent, $agent, $agent, managedAgentsDocsExamples()['agent list']);

    $client->agents()->retrieve(AGENT_ID);
    $client->agents()->retrieve(AGENT_ID, ['version' => 1]);
    $client->agents()->update(AGENT_ID, ['description' => null, 'version' => 1, 'metadata' => ['team' => null]]);
    $client->agents()->archive(AGENT_ID);
    $page = $client->agents()->list(['created_at' => ['gte' => '2026-01-01T00:00:00Z'], 'include_archived' => true]);

    expect(array_map(fn (array $entry): string => $entry['request']->getMethod().' '.$entry['request']->getUri()->getPath(), $history))->toBe([
        'GET /v1/agents/'.AGENT_ID,
        'GET /v1/agents/'.AGENT_ID,
        'POST /v1/agents/'.AGENT_ID,
        'POST /v1/agents/'.AGENT_ID.'/archive',
        'GET /v1/agents',
    ])
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('version=1')
        // a null clears a field, or a metadata key
        ->and((string) sentRequest($history, 2)->getBody())->toBe('{"description":null,"version":1,"metadata":{"team":null}}')
        ->and((string) sentRequest($history, 3)->getBody())->toBe('{}')
        ->and(urldecode(sentRequest($history, 4)->getUri()->getQuery()))->toBe('created_at[gte]=2026-01-01T00:00:00Z&include_archived=true')
        ->and($page)->toBeInstanceOf(AgentListResponse::class)
        ->nextPage->toBe('next_page')
        ->and($page->data[0]->id)->toBe(AGENT_ID);

    foreach (array_keys($history) as $index) {
        expect(sentRequest($history, $index)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01');
    }
});

test('an agent read, changed and sent back keeps the empty objects in its tools', function () {
    $history = [];
    $client = historyClient($history, managedAgentsCustomToolAgent(), managedAgentsCustomToolAgent(), managedAgentsCustomToolAgent());
    $sent = json_encode(json_decode(managedAgentsCustomToolAgent())->tools);

    $agent = $client->agents()->retrieve(AGENT_ID);
    $client->agents()->update(AGENT_ID, ['tools' => $agent->tools, 'metadata' => $agent->metadata]);
    $client->agents()->create(['name' => 'Copy', 'model' => 'claude-haiku-4-5', 'tools' => $agent->toArray()['tools'], 'metadata' => []]);

    expect((string) sentRequest($history, 1)->getBody())->toBe('{"tools":'.$sent.',"metadata":{}}')
        ->and((string) sentRequest($history, 2)->getBody())->toBe('{"name":"Copy","model":"claude-haiku-4-5","tools":'.$sent.',"metadata":{}}');
});

test('metadata keyed 0, 1, ... stays an object, and lists stay lists', function () {
    $history = [];
    $client = historyClient($history, managedAgentsDocsExamples()['agent']);

    $client->agents()->update(AGENT_ID, ['metadata' => ['a', 'b'], 'tools' => [], 'skills' => [], 'mcp_servers' => null]);

    expect((string) sentRequest($history)->getBody())->toBe('{"metadata":{"0":"a","1":"b"},"tools":[],"skills":[],"mcp_servers":null}');
});

test('agents are walked page by page, the filters carried over', function () {
    $history = [];
    $agent = managedAgentsDocsExamples()['agent'];
    $client = historyClient($history, managedAgentsDocsExamples()['agent list'], '{"data":['.$agent.']}');

    expect(iterator_to_array($client->agents()->iterate(['include_archived' => true]), false))->toHaveCount(2)
        ->and(sentRequest($history, 1)->getUri()->getPath())->toBe('/v1/agents')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('include_archived=true&page=next_page');
});

test('an agent\'s versions are walked page by page, and a page without a cursor is the last', function () {
    $history = [];
    $agent = managedAgentsDocsExamples()['agent'];
    // composed: a second page, without the key, as the API answers a list that ends
    $client = historyClient($history, managedAgentsDocsExamples()['agent list'], '{"data":['.$agent.']}');

    $versions = iterator_to_array($client->agents()->versions()->iterate(AGENT_ID, ['limit' => 1]), false);

    expect($versions)->toHaveCount(2)
        ->and($versions[1]->version)->toBe(1)
        ->and(sentRequest($history)->getUri()->getPath())->toBe('/v1/agents/'.AGENT_ID.'/versions')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('limit=1')
        ->and(sentRequest($history, 1)->getUri()->getQuery())->toBe('limit=1&page=next_page');
});

test('the beta joins those the caller sends, once', function () {
    $history = [];
    $client = historyClient($history, managedAgentsDocsExamples()['agent'], managedAgentsDocsExamples()['agent']);

    $client->agents()->retrieve(AGENT_ID, ['betas' => ['managed-agents-2026-04-01', 'another-beta']]);
    $client->withOptions(['betas' => ['managed-agents-2026-04-01']])->agents()->retrieve(AGENT_ID);

    expect(sentRequest($history)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01,another-beta')
        ->and(sentRequest($history)->getUri()->getQuery())->toBe('')
        ->and(sentRequest($history, 1)->getHeaderLine('anthropic-beta'))->toBe('managed-agents-2026-04-01');
});

test('the fake records agents and walks its default page once', function () {
    $fake = new ClientFake;

    $agent = $fake->agents()->create(['name' => 'Support', 'model' => 'claude-opus-5-6']);
    $fake->agents()->retrieve(AGENT_ID, ['version' => 2]);
    $fake->agents()->update(AGENT_ID, ['system' => null]);
    $fake->agents()->archive(AGENT_ID);

    expect($agent->id)->toBe(AGENT_ID)
        ->and(iterator_to_array($fake->agents()->iterate()))->toHaveCount(1)
        ->and(iterator_to_array($fake->agents()->versions()->iterate(AGENT_ID)))->toHaveCount(1);

    $fake->assertSent(Agents::class, fn (string $method, mixed $parameters = null): bool => $method === 'create' && is_array($parameters) && $parameters['name'] === 'Support');
    $fake->assertSent(Agents::class, fn (string $method, mixed $id = null, mixed $parameters = null): bool => $method === 'retrieve' && $id === AGENT_ID && $parameters === ['version' => 2]);
    $fake->assertSent(Agents::class, 5);
    $fake->assertSent(AgentVersions::class, 1);
});
