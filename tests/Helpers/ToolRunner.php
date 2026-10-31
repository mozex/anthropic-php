<?php

declare(strict_types=1);

use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;
use Anthropic\Tools\Tool;

// The tool runner page's example: get_weather and calculate_sum, asked about Paris and 15 + 27. The replies are
// composed in the default fake's envelope.

function runnerWeather(): Tool
{
    return Tool::make('get_weather', fn (string $location, ?string $unit = null): string => (string) json_encode(['temperature' => '20°C', 'condition' => 'Sunny'], JSON_UNESCAPED_UNICODE), 'Get the current weather in a given location.');
}

function runnerSum(): Tool
{
    return Tool::make('calculate_sum', fn (float $a, float $b): string => (string) ($a + $b), 'Add two numbers together.');
}

/**
 * @param  list<array<string, mixed>>  $content
 */
function runnerReply(array $content, string $stopReason = 'tool_use', string $id = 'msg_011CgZT9wyRuVTS1vFiVBniU'): CreateResponse
{
    return CreateResponse::fake(['id' => $id, 'content' => $content, 'stop_reason' => $stopReason]);
}

function runnerCalls(): CreateResponse
{
    return runnerReply([
        Blocks::toolUse('get_weather', ['location' => 'Paris'], 'toolu_01A09q90qw90lq917835lq9'),
        Blocks::toolUse('calculate_sum', ['a' => 15, 'b' => 27], 'toolu_01T1x1fJ34qAmk2tNTrN7Up6'),
    ]);
}

function runnerAnswer(string $id = 'msg_011CgZT9zeQfqX2AGTJXoTEF'): CreateResponse
{
    return runnerReply([Blocks::text('It is 20°C and sunny in Paris, and 15 + 27 is 42.')], 'end_turn', $id);
}

function runnerCompaction(): CreateResponse
{
    // composed: the compaction on demand page's summary block
    return runnerReply([['type' => 'compaction', 'content' => 'The user asked about the weather in Paris and a sum.']], 'compaction', 'msg_01XFDUDYJgAACzvnptvVoYEL');
}

/**
 * @return array<string, mixed>
 */
function runnerParameters(): array
{
    return ['model' => 'claude-haiku-4-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => "What's the weather like in Paris? Also, what's 15 + 27?"]]];
}

/**
 * @return list<array<string, mixed>>
 */
function runnerSent(ClientFake $fake): array
{
    return array_map(fn ($request): array => $request->args()[0], $fake->sent(Messages::class));
}
