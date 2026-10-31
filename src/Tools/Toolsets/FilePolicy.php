<?php

declare(strict_types=1);

namespace Anthropic\Tools\Toolsets;

use Anthropic\Exceptions\ToolError;

/**
 * What the browser's `file_upload` may send and what a download may show Claude: without one, every upload is refused.
 * `LocalFilePolicy` keeps uploads inside directories you name.
 */
interface FilePolicy
{
    /**
     * The paths to upload, as the driver gets them (resolved): a `ToolError` refuses the upload, its text Claude's.
     *
     * @param  list<string>  $paths
     * @return list<string>
     *
     * @throws ToolError
     */
    public function uploadPaths(array $paths): array;

    /**
     * Whether a document Claude names by its ID may be uploaded.
     */
    public function allowsDocument(string $documentId): bool;

    /**
     * Whether a finished download's path may reach Claude, in the `browser_state` block.
     */
    public function showsDownload(string $path): bool;
}
