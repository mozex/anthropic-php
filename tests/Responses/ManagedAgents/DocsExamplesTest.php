<?php

declare(strict_types=1);

use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Agents\AgentResponse;
use Anthropic\Responses\Environments\DeletedEnvironmentResponse;
use Anthropic\Responses\Environments\EnvironmentListResponse;
use Anthropic\Responses\Environments\EnvironmentResponse;
use Anthropic\Responses\Sessions\DeletedSessionResourceResponse;
use Anthropic\Responses\Sessions\DeletedSessionResponse;
use Anthropic\Responses\Sessions\SessionListResponse;
use Anthropic\Responses\Sessions\SessionResourceListResponse;
use Anthropic\Responses\Sessions\SessionResourceResponse;
use Anthropic\Responses\Sessions\SessionResponse;

test('docs examples round-trip through toArray()', function (string $class, string $example) {
    $attributes = json_decode(managedAgentsDocsExamples()[$example], true);

    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with([
    'agent' => [AgentResponse::class, 'agent'],
    'agent (guide)' => [AgentResponse::class, 'agent (guide)'],
    'agent list' => [AgentListResponse::class, 'agent list'],
    'environment' => [EnvironmentResponse::class, 'environment'],
    'environment list' => [EnvironmentListResponse::class, 'environment list'],
    'deleted environment' => [DeletedEnvironmentResponse::class, 'deleted environment'],
    'session' => [SessionResponse::class, 'session'],
    'session list' => [SessionListResponse::class, 'session list'],
    'deleted session' => [DeletedSessionResponse::class, 'deleted session'],
    'file resource' => [SessionResourceResponse::class, 'file resource'],
    'repository resource' => [SessionResourceResponse::class, 'repository resource'],
    'resource list' => [SessionResourceListResponse::class, 'resource list'],
    'deleted resource' => [DeletedSessionResourceResponse::class, 'deleted resource'],
]);

test('the shapes no example shows round-trip too, and gain no key', function (string $class, array $attributes) {
    expect($class::from($attributes, meta())->toArray())->toBe($attributes);
})->with(fn (): array => managedAgentsComposedShapes());

test('an agent gives {} back in its tools\' schemas, plain arrays on the property, and builds from its own array', function () {
    $json = managedAgentsCustomToolAgent();
    $agent = AgentResponse::from(json_decode($json, true), meta());
    $again = AgentResponse::from($agent->toArray(), meta());

    expect(json_encode($agent->toArray()['tools']))->toBe(json_encode(json_decode($json)->tools))
        ->and($agent->tools[0]['input_schema'])->toBe(['type' => 'object', 'properties' => []])
        ->and($again->tools)->toBe($agent->tools)
        ->and(json_encode($again->toArray()['tools']))->toBe(json_encode($agent->toArray()['tools']))
        ->and(json_encode(AgentResponse::fake($agent->toArray())->toArray()['tools']))->toBe(json_encode($agent->toArray()['tools']));
});

test('a session does the same for the agent it runs', function () {
    $session = json_decode(managedAgentsDocsExamples()['session'], true);
    $agent = json_decode(managedAgentsCustomToolAgent(), true);
    $session['agent']['tools'] = $agent['tools'];

    $response = SessionResponse::from($session, meta());

    expect(json_encode($response->toArray()['agent']['tools']))->toBe(json_encode(json_decode(managedAgentsCustomToolAgent())->tools))
        ->and($response->agent->tools)->toBe($agent['tools']);
});

test('the agents a session can hand work to keep theirs too, whichever way they are listed', function (array $multiagent, string $path) {
    // composed: no docs example shows a session's subagents
    $session = json_decode(managedAgentsDocsExamples()['session'], true);
    $agent = json_decode(managedAgentsCustomToolAgent(), true);
    $session['agent']['multiagent'] = $multiagent;
    $list = &$session['agent']['multiagent'];

    foreach (explode('.', $path) as $key) {
        $list = &$list[$key];
    }

    $list[] = $agent;
    unset($list);
    $tools = json_encode(json_decode(managedAgentsCustomToolAgent())->tools);

    $response = SessionResponse::from($session, meta());
    $again = SessionResponse::from($response->toArray(), meta());

    expect(json_encode($response->toArray()['agent']['multiagent']))->toContain('"tools":'.$tools)
        ->not->toContain('"properties":[]')
        ->and($response->agent->multiagent)->toBe($session['agent']['multiagent'])
        ->and($again->agent->multiagent)->toBe($response->agent->multiagent);
})->with([
    'coordinator' => [['type' => 'coordinator', 'agents' => []], 'agents'],
    'subagents' => [['type' => 'multiagent_20261001', 'advisor' => ['type' => 'disabled'], 'subagents' => ['type' => 'enabled', 'inline_agents' => ['type' => 'enabled'], 'predefined_agents' => []], 'workflows' => ['type' => 'disabled']], 'subagents.predefined_agents'],
    'workflows' => [['type' => 'multiagent_20261001', 'advisor' => ['type' => 'disabled'], 'subagents' => ['type' => 'disabled'], 'workflows' => ['type' => 'enabled', 'inline_agents' => ['type' => 'enabled'], 'predefined_agents' => []]], 'workflows.predefined_agents'],
]);

test('a deletion reads its ID under either name', function (string $class, string $property, string $key) {
    expect($class::from(['type' => 'deleted', 'id' => 'the_id'], meta()))
        ->id->toBe('the_id')
        ->{$property}->toBe('the_id')
        ->toArray()->toBe(['type' => 'deleted', 'id' => 'the_id'])
        ->and($class::from(['type' => 'deleted', $key => 'the_id'], meta())->id)->toBe('the_id');
})->with([
    'environment' => [DeletedEnvironmentResponse::class, 'environmentId', 'environment_id'],
    'session' => [DeletedSessionResponse::class, 'sessionId', 'session_id'],
    'resource' => [DeletedSessionResourceResponse::class, 'sessionResourceId', 'session_resource_id'],
]);
