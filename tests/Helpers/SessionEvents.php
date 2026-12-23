<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Factory;
use Anthropic\Responses\Sessions\SessionEvent;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\StreamInterface;

/**
 * Every session event the docs show, as JSON text: the references' list and stream examples, then the guides', whose
 * `...` are dropped.
 *
 * https://platform.claude.com/docs/en/api/beta/sessions/events
 * https://platform.claude.com/docs/en/managed-agents/event-deltas
 * https://platform.claude.com/docs/en/managed-agents/permission-policies
 * https://platform.claude.com/docs/en/managed-agents/session-threads
 * https://platform.claude.com/docs/en/managed-agents/workflow-runs
 * https://platform.claude.com/docs/en/managed-agents/define-outcomes
 *
 * @return array<string, string>
 */
function sessionEventDocsExamples(): array
{
    return [
        'user.message' => '{"id":"sevt_011CZkZGPp1iBcp4kaQSihUm","content":[{"text":"Where is my order #1234?","type":"text"}],"type":"user.message","processed_at":"2026-03-15T10:00:00Z"}',
        'agent.message' => '{"id":"sevt_011CZkZHPq1jCdq5mbRTjiVn","content":[{"text":"Let me look up order #1234 for you.","type":"text"}],"processed_at":"2026-03-15T10:00:00Z","type":"agent.message"}',
        'event_start' => '{"type":"event_start","event":{"type":"agent.message","id":"sevt_01abc"}}',
        'event_delta' => '{"type":"event_delta","event_id":"sevt_01abc","delta":{"type":"content_delta","index":0,"content":{"type":"text","text":"Here is the summary"}}}',
        'agent.tool_use' => '{"type":"agent.tool_use","id":"sevt_01def","name":"bash","input":{"command":"pip install -r requirements.txt"},"evaluated_permission":"ask","evaluation":{"type":"always_ask"},"processed_at":"2026-03-25T14:01:45Z"}',
        'agent.tool_use (denied)' => '{"type":"agent.tool_use","id":"sevt_01pqr","name":"bash","input":{"command":"rm -rf /workspace/reports"},"evaluated_permission":"deny","evaluation":{"type":"auto","evaluated_permission":{"type":"deny","reason_code":"high_risk"}},"processed_at":"2026-03-25T14:05:12Z"}',
        'session.thread_status_idle' => '{"type":"session.thread_status_idle","id":"sevt_01ABC","session_thread_id":"sthr_01DEF","agent_name":"code-reviewer","stop_reason":{"type":"requires_action","event_ids":["sevt_01XYZ"]}}',
        'workflow_run.created' => '{"type":"workflow_run.created","id":"sevt_01abc","workflow_run_id":"wrun_01J8XkN5uT3vHpLqRfWdY2","name":"Find change-of-control clauses","description":"Reads each contract and lists those that have the clause.","phases":[{"id":"wrph_01Kd3a1f3","name":"Read the contracts","description":"Reads each contract for the clause."},{"id":"wrph_01Kd3b7c9","name":"Reconcile the findings","description":null}],"processed_at":"2026-10-09T14:01:45Z"}',
        'workflow_run.phase_started' => '{"type":"workflow_run.phase_started","id":"sevt_01def","workflow_run_id":"wrun_01J8XkN5uT3vHpLqRfWdY2","workflow_run_phase_id":"wrph_01Kd3a1f3","processed_at":"2026-10-09T14:01:46Z"}',
        'workflow_run.status_ended' => '{"type":"workflow_run.status_ended","id":"sevt_01ghi","workflow_run_id":"wrun_01J8XkN5uT3vHpLqRfWdY2","result":{"type":"completed"},"processed_at":"2026-10-09T14:09:12Z"}',
        'span.outcome_evaluation_start' => '{"type":"span.outcome_evaluation_start","id":"sevt_01def","outcome_id":"outc_01a","iteration":0,"processed_at":"2026-03-25T14:01:45Z"}',
        'span.outcome_evaluation_ongoing' => '{"type":"span.outcome_evaluation_ongoing","id":"sevt_01ghi","outcome_id":"outc_01a","iteration":0,"processed_at":"2026-03-25T14:02:10Z"}',
        'span.outcome_evaluation_end' => '{"type":"span.outcome_evaluation_end","id":"sevt_01jkl","outcome_evaluation_start_id":"sevt_01def","outcome_id":"outc_01a","result":"satisfied","explanation":"All 12 criteria met: revenue projections use 5 years of historical data, WACC assumptions are stated, sensitivity table is included","iteration":0,"usage":{"input_tokens":2400,"output_tokens":350,"cache_creation_input_tokens":0,"cache_read_input_tokens":1800},"processed_at":"2026-03-25T14:03:00Z"}',
    ];
}

/**
 * The events no docs example shows, composed from the stream reference's field lists, as JSON text.
 *
 * @return array<string, string>
 */
function sessionEventComposedShapes(): array
{
    $at = '"id":"sevt_01mno","processed_at":"2026-03-25T14:01:45Z"';
    $thread = '"session_thread_id":"sthr_01DEF","agent_name":"code-reviewer"';
    $run = '"workflow_run_id":"wrun_01J8XkN5uT3vHpLqRfWdY2"';
    $content = '"content":[{"type":"text","text":"sunny"}]';
    $agent = json_decode(managedAgentsDocsExamples()['session'], true)['agent'];
    $agent['tools'] = 'TOOLS';
    $agent = str_replace('"TOOLS"', (string) json_encode(json_decode(managedAgentsCustomToolAgent())->tools), (string) json_encode($agent));

    return [
        'user.message (queued)' => '{"type":"user.message","id":"sevt_01mno",'.$content.',"processed_at":null}',
        'user.interrupt' => '{"type":"user.interrupt",'.$at.',"session_thread_id":"sthr_01DEF"}',
        'user.tool_confirmation' => '{"type":"user.tool_confirmation",'.$at.',"result":"deny","tool_use_id":"sevt_01pqr","deny_message":"Not in production."}',
        'user.custom_tool_result' => '{"type":"user.custom_tool_result",'.$at.',"custom_tool_use_id":"sevt_01pqr",'.$content.',"is_error":false}',
        'user.tool_result' => '{"type":"user.tool_result",'.$at.',"tool_use_id":"sevt_01pqr",'.$content.',"is_error":null}',
        'user.define_outcome' => '{"type":"user.define_outcome",'.$at.',"description":"A 2-page summary","max_iterations":3,"outcome_id":"outc_01a","rubric":{"type":"text","content":"Two pages."}}',
        'system.message' => '{"type":"system.message",'.$at.','.$content.'}',
        'agent.thinking' => '{"type":"agent.thinking",'.$at.'}',
        'agent.message (withheld)' => '{"type":"agent.message",'.$at.',"content":[{"type":"text","text":"One. "},{"type":"redacted"},{"type":"text","text":"Two."}]}',
        'agent.custom_tool_use' => '{"type":"agent.custom_tool_use",'.$at.',"name":"find_order","input":{"number":"1234","filter":{},"tags":[]},"evaluated_permission":"allow","evaluation":{"type":"always_allow"},"session_thread_id":"sthr_01DEF"}',
        'agent.custom_tool_use (no input)' => '{"type":"agent.custom_tool_use",'.$at.',"name":"get_time","input":{}}',
        'agent.mcp_tool_use' => '{"type":"agent.mcp_tool_use",'.$at.',"name":"search","mcp_server_name":"github","input":{"0":"a"},"evaluated_permission":"ask"}',
        'agent.mcp_tool_result' => '{"type":"agent.mcp_tool_result",'.$at.',"mcp_tool_use_id":"sevt_01pqr",'.$content.',"is_error":true}',
        'agent.tool_result' => '{"type":"agent.tool_result",'.$at.',"tool_use_id":"sevt_01pqr",'.$content.'}',
        'agent.thread_message_received' => '{"type":"agent.thread_message_received",'.$at.','.$content.',"from_session_thread_id":"sthr_01DEF","from_agent_name":"code-reviewer"}',
        'agent.thread_message_sent' => '{"type":"agent.thread_message_sent",'.$at.','.$content.',"to_session_thread_id":"sthr_01DEF","to_agent_name":null}',
        'agent.thread_context_compacted' => '{"type":"agent.thread_context_compacted",'.$at.'}',
        'session.error' => '{"type":"session.error",'.$at.',"error":{"type":"mcp_connection_failed_error","mcp_server_name":"github","message":"Connection refused","retry_status":{"type":"exhausted"}}}',
        'session.error (tool use limit)' => '{"type":"session.error",'.$at.',"error":{"type":"tool_use_limit_reached_error","message":"Too many rounds","retry_status":{"type":"exhausted"}}}',
        'session.error (compaction limit)' => '{"type":"session.error",'.$at.',"error":{"type":"compaction_limit_reached_error","message":"Compacted too often","retry_status":{"type":"exhausted"}}}',
        'session.error (media)' => '{"type":"session.error",'.$at.',"error":{"type":"media_download_failed_error","content_index":1,"event_id":"sevt_01pqr","message":"Not found","retry_status":{"type":"retrying"}}}',
        'session.status_running' => '{"type":"session.status_running",'.$at.'}',
        'session.status_rescheduled' => '{"type":"session.status_rescheduled",'.$at.'}',
        'session.status_idle' => '{"type":"session.status_idle",'.$at.',"stop_details":null,"stop_reason":{"type":"end_turn"}}',
        'session.status_idle (refusal)' => '{"type":"session.status_idle",'.$at.',"stop_details":{"type":"refusal","category":"cyber","explanation":null},"stop_reason":{"type":"refusal"}}',
        'session.status_terminated' => '{"type":"session.status_terminated",'.$at.'}',
        'session.deleted' => '{"type":"session.deleted",'.$at.'}',
        'session.updated' => '{"type":"session.updated",'.$at.',"agent":'.$agent.',"budget":{"type":"limit","max_list_cost":{"amount":"125","currency":"USD"}},"metadata":{"team":"support"},"title":"Order #1234"}',
        'session.updated (budget removed)' => '{"type":"session.updated",'.$at.',"budget":null}',
        'session.usage' => '{"type":"session.usage",'.$at.',"usage":{"active_seconds":12.5,"cache_creation":{"ephemeral_1h_input_tokens":0,"ephemeral_5m_input_tokens":10},"cache_read_input_tokens":0,"input_tokens":900,"list_cost":{"amount":"1","currency":"USD"},"output_tokens":120,"server_tool_use":{"web_fetch_requests":0,"web_search_requests":1}},"budget":{"type":"limit","max_list_cost":{"amount":"125","currency":"USD"}}}',
        'session.thread_created' => '{"type":"session.thread_created",'.$at.','.$thread.',"workflow_run_id":null}',
        'session.thread_status_running' => '{"type":"session.thread_status_running",'.$at.','.$thread.'}',
        'session.thread_status_rescheduled' => '{"type":"session.thread_status_rescheduled",'.$at.','.$thread.'}',
        'session.thread_status_terminated' => '{"type":"session.thread_status_terminated",'.$at.','.$thread.'}',
        'span.model_request_start' => '{"type":"span.model_request_start",'.$at.'}',
        'span.model_request_end' => '{"type":"span.model_request_end",'.$at.',"is_error":false,"model_request_start_id":"sevt_01pqr","model_usage":{"input_tokens":10,"output_tokens":20,"cache_creation_input_tokens":0,"cache_read_input_tokens":0,"speed":"standard"}}',
        'workflow_run.status_running' => '{"type":"workflow_run.status_running",'.$at.','.$run.'}',
        'workflow_run.status_idle' => '{"type":"workflow_run.status_idle",'.$at.','.$run.'}',
        'workflow_run.status_ended (error)' => '{"type":"workflow_run.status_ended",'.$at.','.$run.',"result":{"type":"error","error":{"type":"timeout_error","message":"Time limit"}}}',
        'workflow_run.error' => '{"type":"workflow_run.error",'.$at.',"workflow_run_id":null,"error":{"type":"max_workflow_runs_error","message":"Too many runs"}}',
        'workflow_run.phase_ended' => '{"type":"workflow_run.phase_ended",'.$at.','.$run.',"workflow_run_phase_id":"wrph_01Kd3a1f3","phase_started_id":"sevt_01def"}',
    ];
}

/**
 * An event with an ID and a type, processed unless its `processed_at` says otherwise.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function sessionEvent(string $type, string $id, array $fields = []): array
{
    return ['type' => $type, 'id' => $id, 'processed_at' => '2026-03-15T10:00:00Z', ...$fields];
}

/**
 * A piece of a preview; one without its index, which the reference has optional, adds to the first block.
 *
 * @return array<string, mixed>
 */
function previewDelta(string $id, string $text, ?int $index = 0): array
{
    return ['type' => 'event_delta', 'event_id' => $id, 'delta' => ['type' => 'content_delta', ...($index === null ? [] : ['index' => $index]), 'content' => ['type' => 'text', 'text' => $text]]];
}

/**
 * A stream's answer: the events as the API frames them, or a body of its own.
 *
 * @param  list<array<string, mixed>|string>|StreamInterface  $events  an event, or the text of a frame
 */
function sessionStream(array|StreamInterface $events): Response
{
    return new Response(200, ['Content-Type' => 'text/event-stream'], $events instanceof StreamInterface ? $events : sessionFrames($events));
}

/**
 * @param  list<array<string, mixed>|string>  $events
 */
function sessionFrames(array $events): string
{
    return ": connected\n\n".implode('', array_map(fn (array|string $event): string => is_string($event) ? $event : "event: message\ndata: ".json_encode($event)."\n\n", $events));
}

/**
 * The session's own answer, in a status.
 */
function sessionStatus(string $status): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], str_replace('"status":"idle"', '"status":"'.$status.'"', managedAgentsDocsExamples()['session']));
}

/**
 * A page of the session's history, the last one without a cursor.
 *
 * @param  list<array<string, mixed>>  $events
 */
function sessionHistory(array $events, ?string $nextPage = null): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['data' => $events, ...($nextPage === null ? [] : ['next_page' => $nextPage])]));
}

/**
 * A client that answers each request with the next response or exception, and keeps every request in `$history`.
 *
 * @param  array<int, array<string, mixed>>  $history
 */
function scriptedClient(array &$history, Response|Throwable ...$answers): Client
{
    return scriptedFactory($history, ...$answers)->make();
}

/**
 * The factory of such a client, for one with settings of its own.
 *
 * @param  array<int, array<string, mixed>>  $history
 */
function scriptedFactory(array &$history, Response|Throwable ...$answers): Factory
{
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::history($history));

    return Anthropic::factory()->withApiKey('foo')->withHttpClient(new GuzzleClient(['handler' => $stack]));
}

/**
 * What `follow()` gave, by event ID or, for a preview, its type and the event it's of; with the seconds it paused.
 *
 * @param  array<string, mixed>  $parameters
 * @param  list<array<string, mixed>>  $send
 * @return array{list<string>, list<int>}
 */
function followed(Client $client, array $parameters = [], array $send = []): array
{
    $pauses = [];
    $given = array_map(
        fn (SessionEvent $event): string => $event->id ?? $event->type.' '.$event->eventId,
        iterator_to_array($client->sessions()->events()->follow('sesn_1', $parameters, $send, function (int $seconds) use (&$pauses): void {
            $pauses[] = $seconds;
        })),
    );

    return [$given, $pauses];
}
