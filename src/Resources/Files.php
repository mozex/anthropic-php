<?php

declare(strict_types=1);

namespace Anthropic\Resources;

use Anthropic\Contracts\Resources\FilesContract;
use Anthropic\Responses\Files\DeletedFileResponse;
use Anthropic\Responses\Files\FileListResponse;
use Anthropic\Responses\Files\FileResponse;
use Anthropic\ValueObjects\Transporter\DownloadStream;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\Response;
use Generator;
use Psr\Http\Message\StreamInterface;

class Files implements FilesContract
{
    use Concerns\Paginates;
    use Concerns\Transportable;

    /**
     * The Files API's old beta, which a list still needs for the `before_id` and `after_id` cursors the GA API refuses.
     */
    private const BETA = 'files-api-2025-04-14';

    /**
     * The Managed Agents beta that takes those cursors itself.
     */
    private const MANAGED_AGENTS_BETA = 'managed-agents-2026-04-01';

    /**
     * Uploads a file to be referenced in future API calls: `file` an `Upload` (with its name and content type) or a
     * stream, and `expires_in_seconds` to have it expire.
     *
     * @see https://platform.claude.com/docs/en/api/files/upload
     *
     * @param  array<string, mixed>  $parameters
     */
    public function upload(array $parameters): FileResponse
    {
        $payload = Payload::upload('files', $parameters);

        /** @var Response<array{id: string, type: string, filename: string, mime_type: string, size_bytes: int, created_at: string, downloadable?: bool, expires_at?: string|null, scope?: array{id: string, type: string}}> $response */
        $response = $this->transporter->requestObject($payload);

        return FileResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists files belonging to the workspace of the API key, a page at a time (`page` takes the last page's
     * `nextPage`). The `before_id` and `after_id` cursors of the beta still work: such a list goes out with the old beta,
     * unless a Managed Agents beta that takes them is already sent.
     *
     * @see https://platform.claude.com/docs/en/api/files/list
     *
     * @param  array<string, mixed>  $parameters
     */
    public function list(array $parameters = []): FileListResponse
    {
        $payload = Payload::list('files', $parameters);

        if (self::needsBeta($parameters)) {
            $payload = $payload->withBetas([self::BETA]);
        }

        /** @var Response<array{data: array<int, array{id: string, type: string, filename: string, mime_type: string, size_bytes: int, created_at: string, downloadable?: bool, expires_at?: string|null, scope?: array{id: string, type: string}}>, first_id?: ?string, last_id?: ?string, has_more?: bool, next_page?: ?string}> $response */
        $response = $this->transporter->requestObject($payload);

        return FileListResponse::from($response->data(), $response->meta());
    }

    /**
     * Lists every file, page by page: the client follows the cursor until the last page and yields one
     * `FileResponse` at a time. Nothing is requested until you loop over it.
     *
     * @param  array<string, mixed>  $parameters
     * @return Generator<int, FileResponse, mixed, void>
     */
    public function iterate(array $parameters = []): Generator
    {
        return $this->paginate($parameters, $this->list(...), fn (FileListResponse $page): array => $page->data);
    }

    /**
     * Retrieves metadata for a specific file.
     *
     * @see https://platform.claude.com/docs/en/api/files/retrieve_metadata
     */
    public function retrieveMetadata(string $fileId): FileResponse
    {
        $payload = Payload::retrieve('files', $fileId);

        /** @var Response<array{id: string, type: string, filename: string, mime_type: string, size_bytes: int, created_at: string, downloadable?: bool, expires_at?: string|null, scope?: array{id: string, type: string}}> $response */
        $response = $this->transporter->requestObject($payload);

        return FileResponse::from($response->data(), $response->meta());
    }

    /**
     * Downloads the contents of a file created by skills or the code execution tool.
     *
     * @see https://platform.claude.com/docs/en/api/files/download
     */
    public function download(string $fileId): string
    {
        return $this->transporter->requestContent(Payload::retrieveContent('files', $fileId));
    }

    /**
     * Downloads the contents of a file as a stream, read as you go, so a large file never sits in memory whole. A
     * download cut off partway throws a `TransporterException` as it's read.
     *
     * @see https://platform.claude.com/docs/en/api/files/download
     */
    public function downloadStream(string $fileId): StreamInterface
    {
        return DownloadStream::fromResponse($this->transporter->requestStream(Payload::retrieveContent('files', $fileId)));
    }

    /**
     * Deletes a file.
     *
     * @see https://platform.claude.com/docs/en/api/files/delete
     */
    public function delete(string $fileId): DeletedFileResponse
    {
        $payload = Payload::delete('files', $fileId);

        /** @var Response<array{id: string, type: string}> $response */
        $response = $this->transporter->requestObject($payload);

        return DeletedFileResponse::from($response->data(), $response->meta());
    }

    /**
     * Whether a list needs the old beta: it pages with `before_id` or `after_id`, which only the beta and the first
     * Managed Agents beta take (the later ones don't), and the caller sends neither (the old beta switches a Managed
     * Agents list back to its shapes).
     *
     * @param  array<string, mixed>  $parameters
     */
    private static function needsBeta(array $parameters): bool
    {
        if (! array_key_exists('before_id', $parameters) && ! array_key_exists('after_id', $parameters)) {
            return false;
        }

        $betas = $parameters['betas'] ?? [];

        foreach (is_array($betas) ? $betas : [] as $beta) {
            if (is_string($beta) && in_array(trim($beta), [self::BETA, self::MANAGED_AGENTS_BETA], true)) {
                return false;
            }
        }

        return true;
    }
}
