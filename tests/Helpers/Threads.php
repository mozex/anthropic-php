<?php

declare(strict_types=1);

use Anthropic\Exceptions\BadRequestException;
use Anthropic\Exceptions\NotFoundException;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Testing\Blocks;
use Anthropic\Testing\ClientFake;
use Anthropic\Threads\MessageThread;

// The replies carry IDs and the errors the texts the API answers a thread with; the turns are the official SDK's
// thread example ("Hello", "And again").

/**
 * @param  array<string, mixed>  $overrides
 */
function threadReply(string $id = 'msg_011CgZT9wyRuVTS1vFiVBniU', string $text = 'Hello!', array $overrides = []): CreateResponse
{
    return CreateResponse::fake(['id' => $id, 'content' => [Blocks::text($text)], ...$overrides]);
}

function alreadyContinued(): BadRequestException
{
    return BadRequestException::fake(['message' => 'The requested `previous_message_id` has already been continued. Each response `id` may be continued at most once; continue from the Thread\'s most recent response `id`.', 'details' => ['error_code' => 'thread_already_continued']]);
}

function threadNotFound(): NotFoundException
{
    return NotFoundException::fake(['message' => 'No thread state was found for the requested `previous_message_id`. Replay the full conversation with `thread: {"type": "create"}` to start a new Thread.', 'details' => ['error_code' => 'thread_not_found']]);
}

/**
 * The arguments each Messages call was sent with.
 *
 * @return list<array<string, mixed>>
 */
function sentTurns(ClientFake $fake): array
{
    return array_map(fn ($request): array => $request->args()[0], $fake->sent(Messages::class));
}

function threadOn(ClientFake $fake, array $parameters = [], bool $continueUnthreaded = false): MessageThread
{
    return $fake->messages()->thread(['model' => 'claude-haiku-4-5', 'max_tokens' => 1024, 'system' => 'Answer in one short sentence.', ...$parameters], $continueUnthreaded);
}
