<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\SkillsContract;
use Anthropic\Responses\Skills\DeletedSkillResponse;
use Anthropic\Responses\Skills\SkillListResponse;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;

class Skills implements SkillsContract
{
    use Concerns\Paginates;
    use Concerns\Transportable;
    use Concerns\UploadsSkillFiles;

    /**
     * Creates a custom skill from its files: `files` a list of `Upload`s, each named with its path inside the skill
     * (`refunds/SKILL.md`, which `Upload::fromDirectory()` builds from a directory), or one zip archive; `display_name`
     * to label it (else the `SKILL.md` `name`).
     *
     * @see https://platform.claude.com/docs/en/api/skills/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): SkillResponse
    {
        $payload = Payload::upload('skills', self::withFileList($parameters));

        /** @var Response<array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return SkillResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists the skills of the workspace, Anthropic's included (`source` `custom` or `anthropic` to filter), a page at a
     * time (`page` takes the last page's `nextPage`).
     *
     * @see https://platform.claude.com/docs/en/api/skills/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): SkillListResponse
    {
        $payload = Payload::list('skills', $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return SkillListResponse::from($response->data(), $response->meta());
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

    /**
     * Retrieves a skill.
     *
     * @see https://platform.claude.com/docs/en/api/skills/retrieve
     */
    public function retrieve(string $skillId): SkillResponse
    {
        $payload = Payload::retrieve('skills', $skillId);

        /** @var Response<array{id: string, type: string, display_name: string, latest_version_id: string, source: array{type: string}, created_at: string, updated_at: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return SkillResponse::from($response->data(), $response->meta());
    }

    /**
     * Deletes a skill and every version of it.
     *
     * @see https://platform.claude.com/docs/en/api/skills/delete
     */
    public function delete(string $skillId): DeletedSkillResponse
    {
        $payload = Payload::delete('skills', $skillId);

        /** @var Response<array{id: string, type: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedSkillResponse::from($response->data(), $response->meta());
    }

    /**
     * Creates, lists, retrieves, downloads and deletes a skill's versions.
     */
    public function versions(): SkillVersions
    {
        return new SkillVersions($this->transporter);
    }
}
