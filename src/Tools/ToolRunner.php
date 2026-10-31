<?php

declare(strict_types=1);

namespace Anthropic\Tools;

use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Threads\MessageThread;

/**
 * The tool loop, yielding each reply: it sends the request, runs the tools Claude calls and sends their results, until
 * a reply calls none. `messages()->toolRunner()` builds it; with `stream: true` it builds a `StreamingToolRunner`.
 *
 * @extends BaseToolRunner<CreateResponse>
 */
class ToolRunner extends BaseToolRunner
{
    /**
     * @param  array<string, mixed>  $parameters
     */
    protected function request(array $parameters): CreateResponse
    {
        return $this->client->create($parameters);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    protected function threadTurn(MessageThread $thread, array $parameters): CreateResponse
    {
        return $thread->send(null, $parameters);
    }

    /**
     * @param  CreateResponse  $item
     */
    protected function reply(mixed $item): CreateResponse
    {
        return $item;
    }
}
