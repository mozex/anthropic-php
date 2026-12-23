<?php

declare(strict_types=1);

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * The Skills list reference's example.
 *
 * https://platform.claude.com/docs/en/api/skills/list
 *
 * @return array{data: array<int, array<string, mixed>>, next_page: string|null}
 */
function skillsListDocsExample(): array
{
    return [
        'data' => [
            [
                'id' => 'skill_01JAbcdefghijklmnopqrstuvw',
                'created_at' => '2024-10-30T23:58:27.427722Z',
                'display_name' => 'display_name',
                'latest_version_id' => 'latest_version_id',
                'source' => [
                    'type' => 'custom',
                ],
                'type' => 'skill',
                'updated_at' => '2024-10-30T23:58:27.427722Z',
            ],
        ],
        'next_page' => 'next_page',
    ];
}

/**
 * The Skills reference's examples as JSON text, by operation.
 *
 * https://platform.claude.com/docs/en/api/skills
 *
 * @return array<string, string>
 */
function skillsDocsExamples(): array
{
    return [
        'skill' => '{"id":"skill_01JAbcdefghijklmnopqrstuvw","created_at":"2024-10-30T23:58:27.427722Z","display_name":"display_name","latest_version_id":"latest_version_id","source":{"type":"custom"},"type":"skill","updated_at":"2024-10-30T23:58:27.427722Z"}',
        'skill list' => '{"data":[{"id":"skill_01JAbcdefghijklmnopqrstuvw","created_at":"2024-10-30T23:58:27.427722Z","display_name":"display_name","latest_version_id":"latest_version_id","source":{"type":"custom"},"type":"skill","updated_at":"2024-10-30T23:58:27.427722Z"}],"next_page":"next_page"}',
        'deleted skill' => '{"id":"skill_01JAbcdefghijklmnopqrstuvw","skill_id":"skill_01JAbcdefghijklmnopqrstuvw","type":"skill_deleted"}',
        'version' => '{"id":"id","created_at":"2024-10-30T23:58:27.427722Z","description":"description","name":"name","skill_id":"skill_01JAbcdefghijklmnopqrstuvw","type":"skill_version"}',
        'version list' => '{"data":[{"id":"id","created_at":"2024-10-30T23:58:27.427722Z","description":"description","name":"name","skill_id":"skill_01JAbcdefghijklmnopqrstuvw","type":"skill_version"}],"next_page":"next_page"}',
        'deleted version' => '{"id":"id","skill_version_id":"skill_version_id","type":"skill_version_deleted"}',
    ];
}

/**
 * The Skills guide's example skill, `financial_skill/`: its `SKILL.md` and its script.
 *
 * https://platform.claude.com/docs/en/build-with-claude/skills-guide#creating-a-skill
 *
 * @return array<string, string>
 */
function skillsGuideFiles(): array
{
    return [
        'financial_skill/SKILL.md' => "---\nname: financial-skill\ndescription: Docs example skill.\n---\n",
        'financial_skill/analyze.py' => "print(\"financial analysis helper\")\n",
    ];
}

/**
 * A client over a Guzzle mock that answers with the given JSON bodies in order and keeps every request in `$history`.
 *
 * @param  array<int, array<string, mixed>>  $history
 */
function historyClient(array &$history, string ...$bodies): Client
{
    $stack = HandlerStack::create(new MockHandler(array_map(
        fn (string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body),
        $bodies,
    )));
    $stack->push(Middleware::history($history));

    return Anthropic::factory()->withApiKey('foo')->withHttpClient(new GuzzleClient(['handler' => $stack]))->make();
}

/**
 * The request a history entry holds.
 *
 * @param  array<int, array<string, mixed>>  $history
 */
function sentRequest(array $history, int $index = 0): RequestInterface
{
    $request = $history[$index]['request'] ?? null;

    return $request instanceof RequestInterface ? $request : throw new RuntimeException("No request {$index}.");
}
