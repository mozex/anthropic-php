<?php

declare(strict_types=1);

use Anthropic\Responses\Sessions\SentSessionEventsResponse;
use Anthropic\Responses\Sessions\SessionAgent;
use Anthropic\Responses\Sessions\SessionEvent;
use Anthropic\Responses\Sessions\SessionEventListResponse;
use Anthropic\Responses\Sessions\SessionPreviews;
use Anthropic\Responses\Sessions\SessionUsage;

/**
 * The events a stream reference lists, without the page's other types.
 *
 * https://platform.claude.com/docs/en/api/beta/sessions/events/stream
 */
const SESSION_EVENT_TYPES = [
    'user.message', 'user.interrupt', 'user.tool_confirmation', 'user.custom_tool_result', 'agent.custom_tool_use', 'agent.message', 'agent.thinking', 'agent.mcp_tool_use',
    'agent.mcp_tool_result', 'agent.tool_use', 'agent.tool_result', 'agent.thread_message_received', 'agent.thread_message_sent', 'agent.thread_context_compacted', 'session.error',
    'session.status_rescheduled', 'session.status_running', 'session.status_idle', 'session.status_terminated', 'session.thread_created', 'span.outcome_evaluation_start',
    'span.outcome_evaluation_end', 'span.model_request_start', 'span.model_request_end', 'span.outcome_evaluation_ongoing', 'user.define_outcome', 'session.deleted',
    'session.thread_status_running', 'session.thread_status_idle', 'session.thread_status_terminated', 'user.tool_result', 'session.thread_status_rescheduled', 'session.updated',
    'event_start', 'event_delta', 'system.message', 'session.usage', 'workflow_run.created', 'workflow_run.status_ended', 'workflow_run.phase_started', 'workflow_run.phase_ended',
    'workflow_run.status_running', 'workflow_run.status_idle', 'workflow_run.error',
];

function readSessionEvent(string $name): SessionEvent
{
    $events = SessionEventListResponse::from(json_decode('{"data":['.[...sessionEventDocsExamples(), ...sessionEventComposedShapes()][$name].']}', true), meta());

    return $events->data[0];
}

test('there is an example of every event the reference lists', function () {
    $types = array_map(fn (string $json): string => json_decode($json, true)['type'], [...sessionEventDocsExamples(), ...sessionEventComposedShapes()]);

    expect(SESSION_EVENT_TYPES)->toHaveCount(44)
        ->and(array_diff(SESSION_EVENT_TYPES, $types))->toBe([])
        ->and(array_diff($types, SESSION_EVENT_TYPES))->toBe([]);
});

test('an event keeps everything it came with, and gains no key', function (string $json) {
    $history = [];
    $client = scriptedClient($history, sessionStream(["data: {$json}\n\n"]));
    $list = historyClient($history, '{"data":['.$json.']}');
    $expected = json_encode(json_decode($json));

    $listed = $list->sessions()->events()->list('sesn_1')->data[0];
    $streamed = iterator_to_array($client->sessions()->events()->stream('sesn_1'))[0];

    // as JSON, so {} and [] stay apart
    expect(json_encode($listed->toArray()))->toBe($expected)
        ->and(json_encode($streamed->toArray()))->toBe($expected)
        ->and($streamed)->toEqual($listed)
        ->and(json_encode(SessionEvent::from($listed->toArray())->toArray()))->toBe($expected);
})->with(fn (): array => array_map(fn (string $json): array => [$json], [...sessionEventDocsExamples(), ...sessionEventComposedShapes()]));

test('the fields of a message, a call and its answer', function () {
    expect(readSessionEvent('user.message'))
        ->type->toBe('user.message')
        ->id->toBe('sevt_011CZkZGPp1iBcp4kaQSihUm')
        ->processedAt->toBe('2026-03-15T10:00:00Z')
        ->content->toBe([['text' => 'Where is my order #1234?', 'type' => 'text']])
        ->sessionThreadId->toBeNull()
        ->input->toBeNull()
        ->text()->toBe('Where is my order #1234?')
        ->isToolCall()->toBeFalse()
        ->and(readSessionEvent('user.message (queued)')->processedAt)->toBeNull()
        ->and(readSessionEvent('agent.message (withheld)')->text())->toBe('One. Two.')
        ->and(readSessionEvent('agent.tool_use (denied)'))
        ->name->toBe('bash')
        ->input->toBe(['command' => 'rm -rf /workspace/reports'])
        ->evaluatedPermission->toBe('deny')
        ->evaluation->toBe(['type' => 'auto', 'evaluated_permission' => ['type' => 'deny', 'reason_code' => 'high_risk']])
        ->isToolCall()->toBeTrue()
        ->text()->toBe('')
        ->and(readSessionEvent('agent.custom_tool_use'))
        ->input->toBe(['number' => '1234', 'filter' => [], 'tags' => []])
        ->sessionThreadId->toBe('sthr_01DEF')
        ->isToolCall()->toBeTrue()
        ->and(readSessionEvent('agent.custom_tool_use (no input)'))
        ->input->toBe([])
        ->evaluatedPermission->toBeNull()
        ->evaluation->toBeNull()
        ->and(readSessionEvent('agent.mcp_tool_use'))
        ->mcpServerName->toBe('github')
        ->input->toBe(['a'])
        ->isToolCall()->toBeTrue()
        ->and(readSessionEvent('user.tool_confirmation'))
        ->result->toBe('deny')
        ->toolUseId->toBe('sevt_01pqr')
        ->denyMessage->toBe('Not in production.')
        ->and(readSessionEvent('user.custom_tool_result'))
        ->customToolUseId->toBe('sevt_01pqr')
        ->isError->toBeFalse()
        ->text()->toBe('sunny')
        ->and(readSessionEvent('agent.mcp_tool_result'))
        ->mcpToolUseId->toBe('sevt_01pqr')
        ->isError->toBeTrue()
        ->and(readSessionEvent('agent.thread_message_received'))
        ->fromSessionThreadId->toBe('sthr_01DEF')
        ->fromAgentName->toBe('code-reviewer')
        ->and(readSessionEvent('agent.thread_message_sent'))
        ->toSessionThreadId->toBe('sthr_01DEF')
        ->toAgentName->toBeNull();
});

test('why a session stopped, and the calls it waits for', function () {
    expect(readSessionEvent('session.thread_status_idle'))
        ->stopReason->toBe('requires_action')
        ->agentName->toBe('code-reviewer')
        ->sessionThreadId->toBe('sthr_01DEF')
        ->callsToAnswer()->toBe(['sevt_01XYZ'])
        ->and(readSessionEvent('session.status_idle'))
        ->stopReason->toBe('end_turn')
        ->stopDetails->toBeNull()
        ->callsToAnswer()->toBe([])
        ->and(readSessionEvent('session.status_idle (refusal)')->stopDetails)->toBe(['type' => 'refusal', 'category' => 'cyber', 'explanation' => null])
        ->and(readSessionEvent('session.error')->error)->toBe(['type' => 'mcp_connection_failed_error', 'mcp_server_name' => 'github', 'message' => 'Connection refused', 'retry_status' => ['type' => 'exhausted']])
        ->and(readSessionEvent('user.message')->callsToAnswer())->toBe([]);
});

test('what a session used, and what an update changed', function () {
    $usage = readSessionEvent('session.usage');
    $updated = readSessionEvent('session.updated');

    expect($usage->usage)->toBeInstanceOf(SessionUsage::class)
        ->and($usage->usage->listCost?->amount)->toBe('1')
        ->and($usage->budget?->maxListCost->amount)->toBe('125')
        ->and(readSessionEvent('span.outcome_evaluation_end'))
        ->usage->toBe(['input_tokens' => 2400, 'output_tokens' => 350, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 1800])
        ->result->toBe('satisfied')
        ->outcomeId->toBe('outc_01a')
        ->outcomeEvaluationStartId->toBe('sevt_01def')
        ->iteration->toBe(0)
        ->explanation->toStartWith('All 12 criteria met')
        ->and($updated->agent)->toBeInstanceOf(SessionAgent::class)
        ->and($updated->agent->tools[0]['input_schema'])->toBe(['type' => 'object', 'properties' => []])
        ->and($updated->budget?->maxListCost->amount)->toBe('125')
        ->and($updated->metadata)->toBe(['team' => 'support'])
        ->and($updated->title)->toBe('Order #1234')
        ->and(readSessionEvent('session.updated (budget removed)')->budget)->toBeNull()
        ->and(readSessionEvent('span.model_request_end'))
        ->modelRequestStartId->toBe('sevt_01pqr')
        ->modelUsage->toBe(['input_tokens' => 10, 'output_tokens' => 20, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0, 'speed' => 'standard']);
});

test('outcomes, workflow runs and previews', function () {
    expect(readSessionEvent('user.define_outcome'))
        ->description->toBe('A 2-page summary')
        ->maxIterations->toBe(3)
        ->rubric->toBe(['type' => 'text', 'content' => 'Two pages.'])
        ->and(readSessionEvent('workflow_run.created'))
        ->workflowRunId->toBe('wrun_01J8XkN5uT3vHpLqRfWdY2')
        ->name->toBe('Find change-of-control clauses')
        ->and(readSessionEvent('workflow_run.created')->phases[1])->toBe(['id' => 'wrph_01Kd3b7c9', 'name' => 'Reconcile the findings', 'description' => null])
        ->and(readSessionEvent('workflow_run.status_ended (error)')->result)->toBe(['type' => 'error', 'error' => ['type' => 'timeout_error', 'message' => 'Time limit']])
        ->and(readSessionEvent('workflow_run.phase_ended'))
        ->workflowRunPhaseId->toBe('wrph_01Kd3a1f3')
        ->phaseStartedId->toBe('sevt_01def')
        ->and(readSessionEvent('event_start'))
        ->id->toBeNull()
        ->event->toBe(['type' => 'agent.message', 'id' => 'sevt_01abc'])
        ->eventId->toBe('sevt_01abc')
        ->and(readSessionEvent('event_delta'))
        ->eventId->toBe('sevt_01abc')
        ->delta->toBe(['type' => 'content_delta', 'index' => 0, 'content' => ['type' => 'text', 'text' => 'Here is the summary']])
        ->text()->toBe('Here is the summary');
});

test('an event of a type to come reads, whatever its fields hold', function () {
    $attributes = [
        'type' => 'agent.something_new', 'id' => 7, 'processed_at' => 1, 'content' => 'text', 'input' => 'x', 'result' => 5, 'usage' => 'much', 'stop_reason' => 'done', 'is_error' => 'no',
        'error' => 'broken', 'agent' => ['id' => 'agent_1'], 'budget' => ['amount' => '1'], 'phases' => [1], 'iteration' => '2', 'event' => 'e', 'delta' => 'd', 'new' => ['kept' => true],
    ];
    $event = SessionEvent::from($attributes);

    expect($event->toArray())->toBe($attributes)
        ->and($event['new'])->toBe(['kept' => true])
        ->and(array_filter(get_object_vars($event), fn (mixed $value): bool => $value !== null))->toBe(['type' => 'agent.something_new'])
        ->and($event->text())->toBe('')
        ->and($event->callsToAnswer())->toBe([]);
});

test('an answer without its events, which the reference allows, has none', function () {
    expect(SentSessionEventsResponse::from([], meta()))
        ->data->toBe([])
        ->toArray()->toBe([])
        ->and(SentSessionEventsResponse::from(['data' => []], meta())->toArray())->toBe(['data' => []]);
});

/**
 * @param  list<array<string, mixed>>  $events
 */
function previewsOf(array $events): SessionPreviews
{
    return array_reduce($events, fn (SessionPreviews $previews, array $event): SessionPreviews => $previews->add(SessionEvent::from($event)), new SessionPreviews);
}

test('a preview grows with its deltas and gives way to the whole message', function () {
    $start = json_decode(sessionEventDocsExamples()['event_start'], true);
    $delta = json_decode(sessionEventDocsExamples()['event_delta'], true);
    $previews = previewsOf([$start]);

    expect($previews->text('sevt_01abc'))->toBe('')
        ->and($previews->add(SessionEvent::from($delta))->text('sevt_01abc'))->toBe('Here is the summary')
        ->and($previews->add(SessionEvent::from(previewDelta('sevt_01abc', ' of', null)))->text('sevt_01abc'))->toBe('Here is the summary of')
        ->and($previews->add(SessionEvent::from(previewDelta('sevt_01abc', ' it.', 1)))->all())->toBe(['sevt_01abc' => 'Here is the summary of it.'])
        ->and($previews->add(SessionEvent::from(sessionEvent('agent.tool_use', 'sevt_2')))->all())->toHaveCount(1)
        ->and($previews->add(SessionEvent::from(sessionEvent('agent.message', 'sevt_01abc')))->all())->toBe([])
        ->and($previews->text('sevt_01abc'))->toBeNull()
        // late
        ->and($previews->add(SessionEvent::from(previewDelta('sevt_01abc', 'more')))->all())->toBe([]);
});

test('the end of its model request closes a preview whose message never came', function () {
    $start = json_decode(sessionEventDocsExamples()['event_start'], true);

    expect(previewsOf([$start, previewDelta('sevt_01abc', 'Here'), sessionEvent('span.model_request_end', 'sevt_3')])->all())->toBe([]);
});

test('thinking has no text to preview', function () {
    $previews = previewsOf([['type' => 'event_start', 'event' => ['type' => 'agent.thinking', 'id' => 'sevt_4']], previewDelta('sevt_4', 'x')]);

    expect($previews->all())->toBe([]);
});
