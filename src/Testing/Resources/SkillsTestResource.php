<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\SkillsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\Skills;
use Anthropic\Responses\Skills\DeletedSkillResponse;
use Anthropic\Responses\Skills\SkillListResponse;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;

class SkillsTestResource implements SkillsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return Skills::class;
    }

    public function create(array $parameters): SkillResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function list(array $parameters = []): SkillListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every skill, page by page: the client follows the cursor until the last page and yields one
     * `SkillResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SkillResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (SkillListResponse $page): array => $page->data);
    }

    public function retrieve(string $skillId): SkillResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function delete(string $skillId): DeletedSkillResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function versions(): SkillVersionsTestResource
    {
        return new SkillVersionsTestResource($this->fake);
    }
}
