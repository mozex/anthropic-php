<?php

declare(strict_types=1);

namespace Anthropic\Contracts\Resources;

use Anthropic\Responses\Skills\DeletedSkillResponse;
use Anthropic\Responses\Skills\SkillListResponse;
use Anthropic\Responses\Skills\SkillResponse;
use Generator;

interface SkillsContract
{
    /**
     * Creates a custom skill from its files.
     *
     * @see https://platform.claude.com/docs/en/api/skills/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(array $parameters): SkillResponse;

    /**
     * Lists the skills of the workspace, Anthropic's included.
     *
     * @see https://platform.claude.com/docs/en/api/skills/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): SkillListResponse;

    /**
     * Lists every skill, page by page: the client follows the cursor until the last page and yields one
     * `SkillResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, SkillResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator;

    /**
     * Retrieves a skill.
     *
     * @see https://platform.claude.com/docs/en/api/skills/retrieve
     */
    public function retrieve(string $skillId): SkillResponse;

    /**
     * Deletes a skill and every version of it.
     *
     * @see https://platform.claude.com/docs/en/api/skills/delete
     */
    public function delete(string $skillId): DeletedSkillResponse;

    /**
     * Creates, lists, retrieves and deletes a skill's versions.
     */
    public function versions(): SkillVersionsContract;
}
