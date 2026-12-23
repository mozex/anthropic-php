<?php

declare(strict_types=1);

namespace Anthropic\Threads;

use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Resumption\Turn;

/**
 * A thread's turn in progress, over the requests that make it: what it was given, and what its last request was.
 *
 * @internal
 */
class SentTurn
{
    /**
     * The `system` and `tools` of the thread the last request was part of, as given and as JSON.
     *
     * @var array{fields: array{system: mixed, tools: mixed}, json: array{system: string, tools: string}}
     */
    public array $createdWith = ['fields' => ['system' => null, 'tools' => null], 'json' => ['system' => 'null', 'tools' => 'null']];

    /**
     * The last request without what can change between a request and its replay, when a thread the API lost makes that matter.
     */
    public ?string $fingerprint = null;

    /**
     * The betas the last request named.
     *
     * @var list<mixed>
     */
    public array $betas = [];

    /**
     * Whether a request of the turn started a thread, or went without one.
     */
    public bool $creates = false;

    /**
     * Whether the requests carry the beta that lets a turn be resumed.
     */
    public bool $resumable = false;

    /**
     * The turn as the client resumed it by itself, null while it hasn't.
     */
    public ?Turn $resumed = null;

    /**
     * The response the client last resumed from.
     */
    public ?string $resumedFrom = null;

    /**
     * @param  array<string, mixed>  $fields  the thread's fields as the turn started
     * @param  array<string, mixed>  $parameters  the fields for this turn alone
     * @param  CreateResponse|null  $paused  the reply the turn goes on with
     */
    public function __construct(
        public readonly array $fields,
        public readonly array $parameters,
        public readonly ?CreateResponse $paused,
    ) {}
}
