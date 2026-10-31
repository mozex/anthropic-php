<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\Skills\DeletedSkillVersionResponse;
use Anthropic\Responses\Skills\SkillVersionListResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;
use Generator;

interface SkillVersionsContract
{
    /**
     * Creates a new version of a skill from its whole file set.
     *
     * @see https://platform.claude.com/docs/en/api/skills/versions/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(string $skillId, array $parameters): SkillVersionResponse;

    /**
     * Lists a skill's versions, newest first.
     *
     * @see https://platform.claude.com/docs/en/api/skills/versions/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $skillId, array $parameters = []): SkillVersionListResponse;

    /**
     * Lists every version of a skill, page by page: the client follows the cursor until the last page and yields one
     * `SkillVersionResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SkillVersionResponse, mixed, void>
     */
    public function iterate(string $skillId, array $parameters = []): Generator;

    /**
     * Retrieves a version of a skill: a version ID, or `latest` for the newest.
     *
     * @see https://platform.claude.com/docs/en/api/skills/versions/retrieve
     */
    public function retrieve(string $skillId, string $version = 'latest'): SkillVersionResponse;

    /**
     * Deletes a version of a skill, by its ID.
     *
     * @see https://platform.claude.com/docs/en/api/skills/versions/delete
     */
    public function delete(string $skillId, string $version): DeletedSkillVersionResponse;

    /**
     * Downloads a version's files as a zip archive, by the version's ID.
     *
     * @see https://platform.claude.com/docs/en/api/beta/skills/versions/download
     */
    public function download(string $skillId, string $version): string;
}
