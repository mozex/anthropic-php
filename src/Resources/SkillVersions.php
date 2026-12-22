<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\SkillVersionsContract;
use Anthropic\Responses\Skills\DeletedSkillVersionResponse;
use Anthropic\Responses\Skills\SkillVersionListResponse;
use Anthropic\Responses\Skills\SkillVersionResponse;
use Anthropic\ValueObjects\ResourceUri;
use Anthropic\ValueObjects\Transporter\DownloadStream;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;
use Psr\Http\Message\StreamInterface;

class SkillVersions implements SkillVersionsContract
{
    use Concerns\Paginates;
    use Concerns\Transportable;
    use Concerns\UploadsSkillFiles;

    /**
     * Creates a new version of a skill: `files` its whole file set, as `create()` takes it (a version is a snapshot,
     * so a file left out is gone from it), its `SKILL.md` `name` the skill's.
     *
     * @see https://platform.claude.com/docs/en/api/skills/versions/create
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(string $skillId, array $parameters): SkillVersionResponse
    {
        $payload = Payload::upload(ResourceUri::path('skills', $skillId, 'versions'), self::withFileList($parameters));

        /** @var Response<array{id: string, type: string, skill_id: string, name: string, description: string, created_at: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return SkillVersionResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists a skill's versions, newest first, a page at a time (`page` takes the last page's `nextPage`).
     *
     * @see https://platform.claude.com/docs/en/api/skills/versions/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(string $skillId, array $parameters = []): SkillVersionListResponse
    {
        $payload = Payload::list(ResourceUri::path('skills', $skillId, 'versions'), $parameters);

        /** @var Response<array{data: array<int, array{id: string, type: string, skill_id: string, name: string, description: string, created_at: string}>, next_page: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return SkillVersionListResponse::from($response->data(), $response->meta());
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

    /**
     * Retrieves a version of a skill: a version ID, or `latest` for the newest.
     *
     * @see https://platform.claude.com/docs/en/api/skills/versions/retrieve
     */
    public function retrieve(string $skillId, string $version = 'latest'): SkillVersionResponse
    {
        $payload = Payload::retrieve(ResourceUri::path('skills', $skillId, 'versions'), $version);

        /** @var Response<array{id: string, type: string, skill_id: string, name: string, description: string, created_at: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return SkillVersionResponse::from($response->data(), $response->meta());
    }

    /**
     * Deletes a version of a skill, by its ID. A skill's only version can't go: delete the skill instead.
     *
     * @see https://platform.claude.com/docs/en/api/skills/versions/delete
     */
    public function delete(string $skillId, string $version): DeletedSkillVersionResponse
    {
        $payload = Payload::delete(ResourceUri::path('skills', $skillId, 'versions'), $version);

        /** @var Response<array{id: string, type: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedSkillVersionResponse::from($response->data(), $response->meta());
    }

    /**
     * Downloads a version's files as a zip archive. It takes the version's ID, never `latest` (the API refuses it:
     * read the skill's `latestVersionId`), and a custom skill's only (a workspace key can't download Anthropic's).
     *
     * @see https://platform.claude.com/docs/en/api/beta/skills/versions/download
     */
    public function download(string $skillId, string $version): string
    {
        return $this->transporter->requestContent(Payload::retrieveContent(ResourceUri::path('skills', $skillId, 'versions'), $version));
    }

    /**
     * Downloads a version's zip archive as a stream, read as you go; one cut off partway throws a
     * `TransporterException` as it's read.
     *
     * @see https://platform.claude.com/docs/en/api/beta/skills/versions/download
     */
    public function downloadStream(string $skillId, string $version): StreamInterface
    {
        return DownloadStream::fromResponse($this->transporter->requestStream(Payload::retrieveContent(ResourceUri::path('skills', $skillId, 'versions'), $version)));
    }
}
