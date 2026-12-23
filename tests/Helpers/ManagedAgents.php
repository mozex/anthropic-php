<?php

declare(strict_types=1);

use Anthropic\Responses\Agents\AgentListResponse;
use Anthropic\Responses\Agents\AgentResponse;
use Anthropic\Responses\Environments\EnvironmentResponse;
use Anthropic\Responses\Sessions\SessionListResponse;
use Anthropic\Responses\Sessions\SessionResourceResponse;
use Anthropic\Responses\Sessions\SessionResponse;

/**
 * The Managed Agents references' examples as JSON text, by operation (a create, an update and an archive answer with the
 * retrieve's example), and the agent setup guide's answer to a create, which leaves out what the reference always shows.
 *
 * https://platform.claude.com/docs/en/api/beta/agents
 * https://platform.claude.com/docs/en/api/beta/environments
 * https://platform.claude.com/docs/en/api/beta/sessions
 * https://platform.claude.com/docs/en/managed-agents/agent-setup#create-an-agent
 *
 * @return array<string, string>
 */
function managedAgentsDocsExamples(): array
{
    $agent = '{"id":"agent_011CZkYpogX7uDKUyvBTophP","archived_at":null,"created_at":"2026-03-15T10:00:00Z","description":"A general-purpose starter agent.","execution_identity":{"type":"service_account"},"mcp_servers":[{"name":"example-mcp","type":"url","url":"https://example-server.modelcontextprotocol.io/sse"}],"metadata":{"foo":"bar"},"model":{"id":"claude-opus-5-5","effort":{"type":"low"},"inference_geo":"inference_geo","speed":"standard"},"multiagent":null,"name":"My First Agent","skills":[{"skill_id":"xlsx","type":"anthropic","version":"1"},{"skill_id":"skill_011CZkZFNu9hAbo3jZPRgTmx","type":"custom","version":"2"}],"system":"You are a general-purpose agent that can research, write code, run commands, and use connected tools to complete the user\'s task end to end.","tools":[{"configs":[],"default_config":{"enabled":true,"permission_policy":{"type":"always_ask"}},"type":"agent_toolset_20260401"}],"type":"agent","updated_at":"2026-03-15T10:00:00Z","version":1}';
    $environment = '{"id":"env_011CZkZ9X2dpNyB7HsEFoRfW","archived_at":null,"config":{"networking":{"allow_mcp_servers":false,"allow_package_managers":true,"allowed_hosts":["api.example.com"],"type":"limited"},"packages":{"apt":[],"cargo":[],"gem":[],"go":[],"npm":[],"pip":["pandas","numpy"],"type":"packages"},"type":"cloud"},"created_at":"2026-03-15T10:00:00Z","description":"Python environment with data-analysis packages.","metadata":{},"name":"python-data-analysis","type":"environment","updated_at":"2026-03-15T10:00:00Z","scope":"organization"}';
    $session = '{"id":"sesn_011CZkZAtmR3yMPDzynEDxu7","agent":{"id":"agent_011CZkYpogX7uDKUyvBTophP","description":"A general-purpose starter agent.","execution_identity":{"type":"service_account"},"mcp_servers":[{"name":"example-mcp","type":"url","url":"https://example-server.modelcontextprotocol.io/sse"}],"model":{"id":"claude-opus-5-5","effort":{"type":"low"},"inference_geo":"inference_geo","speed":"standard"},"multiagent":null,"name":"My First Agent","skills":[{"skill_id":"xlsx","type":"anthropic","version":"1"},{"skill_id":"skill_011CZkZFNu9hAbo3jZPRgTmx","type":"custom","version":"2"}],"system":"You are a general-purpose agent that can research, write code, run commands, and use connected tools to complete the user\'s task end to end.","tools":[{"configs":[],"default_config":{"enabled":true,"permission_policy":{"type":"always_ask"}},"type":"agent_toolset_20260401"}],"type":"agent","version":1},"archived_at":null,"async_tools":{"type":"disabled"},"budget":null,"created_at":"2026-03-15T10:00:00Z","environment_id":"env_011CZkZ9X2dpNyB7HsEFoRfW","metadata":{},"outcome_evaluations":[{"completed_at":"2026-03-15T10:02:31Z","description":"Produce a 2-page summary as summary.md","explanation":"All five sections present with inline citations.","iteration":0,"outcome_id":"outc_011CZkZRSw2kEfs6ncTVmjxP","result":"satisfied","type":"outcome_evaluation"}],"resources":[{"id":"sesrsc_011CZkZBJq5dWxk9fVLNcPht","created_at":"2026-03-15T10:00:00Z","file_id":"file_011CNha8iCJcU1wXNR6q4V8w","mount_path":"/uploads/receipt.pdf","type":"file","updated_at":"2026-03-15T10:00:00Z"},{"id":"sesrsc_011CZkZCKr6eXym1gWMPdQiu","created_at":"2026-03-15T10:00:00Z","mount_path":"/workspace/example-repo","type":"github_repository","updated_at":"2026-03-15T10:00:00Z","url":"https://github.com/example-org/example-repo","checkout":{"name":"main","type":"branch"}}],"stats":{"active_seconds":0,"duration_seconds":0},"status":"idle","title":"Order #1234 inquiry","type":"session","updated_at":"2026-03-15T10:00:00Z","usage":{"active_seconds":0,"cache_creation":{"ephemeral_1h_input_tokens":0,"ephemeral_5m_input_tokens":0},"cache_read_input_tokens":0,"input_tokens":0,"list_cost":{"amount":"2500","currency":"USD"},"output_tokens":0,"server_tool_use":{"web_fetch_requests":0,"web_search_requests":3}},"vault_ids":["vlt_011CZkZDLs7fYzm1hXNPeRjv"],"deployment_id":"deployment_id"}';
    $file = '{"id":"sesrsc_011CZkZBJq5dWxk9fVLNcPht","created_at":"2026-03-15T10:00:00Z","file_id":"file_011CNha8iCJcU1wXNR6q4V8w","mount_path":"/uploads/receipt.pdf","type":"file","updated_at":"2026-03-15T10:00:00Z"}';
    $repository = '{"id":"sesrsc_011CZkZCKr6eXym1gWMPdQiu","created_at":"2026-03-15T10:00:00Z","mount_path":"/workspace/example-repo","type":"github_repository","updated_at":"2026-03-15T10:00:00Z","url":"https://github.com/example-org/example-repo","checkout":{"name":"main","type":"branch"}}';

    return [
        'agent' => $agent,
        'agent (guide)' => '{"id":"agent_01HqR2k7vXbZ9mNpL3wYcT8f","type":"agent","name":"Coding Assistant","model":{"id":"claude-opus-5-6","effort":{"type":"medium"},"speed":"standard"},"system":"You are a helpful coding agent.","description":null,"tools":[{"type":"agent_toolset_20260401","default_config":{"permission_policy":{"type":"always_allow"}}}],"skills":[],"mcp_servers":[],"multiagent":null,"metadata":{},"version":1,"created_at":"2026-04-03T18:24:10.412Z","updated_at":"2026-04-03T18:24:10.412Z","archived_at":null}',
        'agent list' => '{"data":['.$agent.'],"next_page":"next_page"}',
        'environment' => $environment,
        'environment list' => '{"data":['.$environment.'],"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo="}',
        'deleted environment' => '{"id":"env_011CZkZ9X2dpNyB7HsEFoRfW","environment_id":"env_011CZkZ9X2dpNyB7HsEFoRfW","type":"environment_deleted"}',
        'session' => $session,
        'session list' => '{"data":['.$session.'],"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo=","prev_page":"page_MjAyNS0wNS0xM1QwMDowMDowMFo="}',
        'deleted session' => '{"id":"sesn_011CZkZAtmR3yMPDzynEDxu7","type":"session_deleted"}',
        'file resource' => $file,
        'repository resource' => $repository,
        'resource list' => '{"data":['.$file.','.$repository.'],"next_page":"page_MjAyNS0wNS0xNFQwMDowMDowMFo="}',
        'deleted resource' => '{"id":"sesrsc_011CZkZBJq5dWxk9fVLNcPht","session_resource_id":"sesrsc_011CZkZBJq5dWxk9fVLNcPht","type":"session_resource_deleted"}',
    ];
}

/**
 * An agent with a custom tool that takes nothing and one whose schema has an empty object inside, as JSON text, so `{}`
 * and `[]` stay apart. composed: no docs example shows one in an answer.
 */
function managedAgentsCustomToolAgent(): string
{
    return '{"id":"agent_011CZkYpogX7uDKUyvBTophP","type":"agent","name":"My First Agent","version":2,"description":null,"model":{"id":"claude-haiku-4-5","speed":"standard"},"system":null,"tools":[{"type":"custom","name":"get_time","description":"Gives the time.","input_schema":{"type":"object","properties":{}},"permission_policy":{"type":"always_allow"}},{"type":"custom","name":"search","description":"Searches.","input_schema":{"type":"object","properties":{"filter":{"type":"object","properties":{}}},"required":[]},"permission_policy":{"type":"always_ask"}},{"type":"agent_toolset_20260401","configs":[],"default_config":{"enabled":true,"permission_policy":{"type":"always_allow"}}}],"mcp_servers":[],"skills":[],"multiagent":null,"execution_identity":{"type":"service_account"},"metadata":{},"created_at":"2026-03-15T10:00:00Z","updated_at":"2026-03-15T10:00:00Z","archived_at":null}';
}

/**
 * Answers no docs example shows, composed from the references' field lists: the class and its payload.
 *
 * @return array<string, array{class-string, array<string, mixed>}>
 */
function managedAgentsComposedShapes(): array
{
    $session = json_decode(managedAgentsDocsExamples()['session'], true);
    $environment = json_decode(managedAgentsDocsExamples()['environment'], true);
    $agent = json_decode(managedAgentsDocsExamples()['agent'], true);

    return [
        // a list that fits one page comes without its cursor
        'one page' => [SessionListResponse::class, ['data' => [$session]]],
        'one page of agents' => [AgentListResponse::class, ['data' => [$agent]]],
        'a null cursor' => [SessionListResponse::class, ['data' => [], 'next_page' => null, 'prev_page' => null]],
        'self-hosted environment' => [EnvironmentResponse::class, [...$environment, 'config' => ['type' => 'self_hosted'], 'description' => null, 'archived_at' => '2026-03-15T10:00:00Z']],
        'agent on AWS' => [AgentResponse::class, [...$agent, 'execution_identity' => ['type' => 'aws_role', 'role_arn' => 'arn:aws:iam::111122223333:role/agent'], 'archived_at' => '2026-03-15T10:00:00Z']],
        'agent with subagents' => [AgentResponse::class, [...$agent, 'description' => null, 'system' => null, 'multiagent' => ['type' => 'multiagent_20261001', 'advisor' => ['type' => 'disabled'], 'subagents' => ['type' => 'enabled', 'inline_agents' => ['type' => 'enabled'], 'predefined_agents' => [['type' => 'agent', 'id' => 'agent_011CZkYqphY8vELVzwCUpqiQ', 'version' => 1]]], 'workflows' => ['type' => 'disabled']]]],
        'a session\'s budget, a new session\'s null counts and seconds with a fraction' => [SessionResponse::class, [
            ...$session,
            'title' => null,
            'async_tools' => ['type' => 'enabled'],
            'budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => '125', 'currency' => 'USD']],
            'outcome_evaluations' => [],
            'resources' => [],
            'stats' => ['active_seconds' => 342.5, 'duration_seconds' => 1200],
            'usage' => ['active_seconds' => 0, 'cache_creation' => null, 'cache_read_input_tokens' => 0, 'input_tokens' => 0, 'list_cost' => null, 'output_tokens' => 0],
            'vault_ids' => [],
        ]],
        'commit checkout' => [SessionResourceResponse::class, [...json_decode(managedAgentsDocsExamples()['repository resource'], true), 'checkout' => ['type' => 'commit', 'sha' => 'a1b2c3d']]],
        'memory store' => [SessionResourceResponse::class, ['type' => 'memory_store', 'memory_store_id' => 'memstore_011CZkZDLs7fYzm1hXNPeRjv', 'access' => 'read_only', 'description' => 'What the team decided.', 'instructions' => null, 'mount_path' => '/mnt/memory/team', 'name' => 'Team']],
    ];
}
