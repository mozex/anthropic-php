<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources\Organization;

use Anthropic\Contracts\Resources\Organization\WorkspaceRateLimitsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Organization\WorkspaceRateLimits;
use Anthropic\Responses\Organization\WorkspaceRateLimitListResponse;
use Anthropic\Responses\Organization\WorkspaceRateLimitResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class WorkspaceRateLimitsTestResource implements WorkspaceRateLimitsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return WorkspaceRateLimits::class;
    }

    public function list(string $workspaceId, array $parameters = []): WorkspaceRateLimitListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every rate-limit entry of a workspace, page by page: the client follows the cursor until the last page
     * and yields one `WorkspaceRateLimitResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, WorkspaceRateLimitResponse, mixed, void>
     */
    public function iterate(string $workspaceId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): WorkspaceRateLimitListResponse => $this->list($workspaceId, $parameters), fn (WorkspaceRateLimitListResponse $page): array => $page->data);
    }

    public function update(string $workspaceId, string $rateLimitId, array $parameters): WorkspaceRateLimitResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }
}
