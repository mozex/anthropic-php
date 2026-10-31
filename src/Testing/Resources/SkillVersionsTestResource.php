<?php

declare(strict_types=1);

namespace Anthropic\Testing\Resources;

use Anthropic\Contracts\Resources\SkillVersionsContract;
use Anthropic\Resources\Concerns\Paginates;
use Anthropic\Resources\SkillVersions;
use Anthropic\Responses\Skills\DeletedSkillVersionResponse;
use Anthropic\Responses\Skills\SkillVersionListResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;
use Anthropic\Testing\Resources\Concerns\Testable;
use Generator;
use Http\Discovery\Psr17Factory;
use Psr\Http\Message\StreamInterface;

class SkillVersionsTestResource implements SkillVersionsContract
{
    use Paginates;
    use Testable;

    protected function resource(): string
    {
        return SkillVersions::class;
    }

    public function create(string $skillId, array $parameters): SkillVersionResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function list(string $skillId, array $parameters = []): SkillVersionListResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Lists every version of a skill, page by page: the client follows the cursor until the last page and yields one
     * `SkillVersionResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SkillVersionResponse, mixed, void>
     */
    public function iterate(string $skillId, array $parameters = []): Generator
    {
        return $this->paginate($parameters, fn (array $parameters): SkillVersionListResponse => $this->list($skillId, $parameters), fn (SkillVersionListResponse $page): array => $page->data);
    }

    public function retrieve(string $skillId, string $version = 'latest'): SkillVersionResponse
    {
        // with the default, so an assertion reads the version either way
        return $this->record(__FUNCTION__, [$skillId, $version]);
    }

    public function delete(string $skillId, string $version): DeletedSkillVersionResponse
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    public function download(string $skillId, string $version): string
    {
        return $this->record(__FUNCTION__, func_get_args());
    }

    /**
     * Answers from `download()`'s queued responses, recording a `download` call, as the real stream's bytes.
     */
    public function downloadStream(string $skillId, string $version): StreamInterface
    {
        return (new Psr17Factory)->createStream($this->download($skillId, $version));
    }
}
