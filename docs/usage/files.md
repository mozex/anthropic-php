---
title: Files
weight: 10
---

The Files API lets you upload documents once and reference them by `file_id` in any later Messages call. It's generally available, so no beta header is needed on either side. If an earlier version had you send `files-api-2025-04-14` on every request, take it out: with it, the Files calls keep the beta's shapes, and `expiresAt` stays `null`.

## Uploading a file

Give `file` an `Upload`: from a path, a stream or bytes in memory, each with the name the file goes under and, if you like, its content type (the API detects the type when you leave it out). A path or a stream is copied into the request body in chunks, which PHP keeps in memory up to 2 MB and in a temporary file beyond that, so a large file never sits in memory whole:

```php
use Anthropic\ValueObjects\Upload;

$response = $client->files()->upload([
    'file' => Upload::fromPath('/path/to/document.pdf'),
]);

$response->id;           // 'file_011CNha8iCJcU1wXNR6q4V8w'
$response->type;         // 'file'
$response->filename;     // 'document.pdf'
$response->mimeType;     // 'application/pdf'
$response->sizeBytes;    // 102400
$response->createdAt;    // '2025-04-15T18:37:24.100435Z'
$response->downloadable; // false
$response->expiresAt;    // null: it doesn't expire
```

`Upload::fromString($pdf, 'report.pdf', 'application/pdf')` sends bytes you already hold, and `Upload::fromStream($stream, 'report.pdf')` a PHP resource or a PSR-7 stream under the name you give. A bare `fopen()` resource still works, but goes under the name its path has, which for an uploaded temporary file is something like `phpA1B2.tmp`.

To have a file expire on its own, add `expires_in_seconds`, from 3,600 (an hour) to 7,776,000 (90 days). `expiresAt` then holds the time it goes:

```php
$response = $client->files()->upload([
    'file' => Upload::fromPath('/path/to/document.pdf'),
    'expires_in_seconds' => 86400,
]);

$response->expiresAt; // '2025-04-16T18:37:24.100435Z'
```

Supported types map to content blocks like this:

| File type | MIME | Use it in |
|-----------|------|-----------|
| PDF | `application/pdf` | `document` block |
| Plain text | `text/plain` | `document` block |
| Images | `image/jpeg`, `image/png`, `image/gif`, `image/webp` | `image` block |
| Code execution inputs | varies (CSV, XLSX, JSON, etc.) | `container_upload` block |

The API detects a type from the file's contents, so a CSV goes in as `text/csv`, which a `document` block refuses. For a CSV, Markdown or other text file Claude should read there, pass the type: `Upload::fromPath('/path/to/prices.csv', contentType: 'text/plain')`.

Max file size is 500 MB. The storage ceiling is 1 TB per organization.

Keep the `id` wherever you'd normally keep a file path. You'll hand it back to the Messages API as a `file_id`.

## Referencing a file in a message

Once you have an `id`, drop it into a content block. For a PDF or text file, that's a `document` block with `source.type` set to `file`:

```php
$response = $client->messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 1024,
    'messages' => [
        [
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'Summarise this document.'],
                [
                    'type' => 'document',
                    'source' => [
                        'type' => 'file',
                        'file_id' => 'file_011CNha8iCJcU1wXNR6q4V8w',
                    ],
                ],
            ],
        ],
    ],
]);
```

For images, swap `document` for `image`:

```php
[
    'type' => 'image',
    'source' => [
        'type' => 'file',
        'file_id' => 'file_011CPMxVD3fHLUhvTqtsQA5w',
    ],
]
```

Same file can be referenced from any number of requests, which is the point of the whole API.

## Listing files

`list()` returns a page of files in the workspace tied to your API key. `limit` goes up to 1000 and defaults to 20, and the next page comes from `nextPage`, passed back as `page`:

```php
$response = $client->files()->list(['limit' => 20]);

foreach ($response->data as $file) {
    $file->id;
    $file->filename;
    $file->sizeBytes;
}

$response->nextPage; // 'page_...', or null on the last page
$next = $client->files()->list(['limit' => 20, 'page' => $response->nextPage]);
```

`hasMore`, `firstId` and `lastId` still work: on a page without them they come from `nextPage` and the page's files. `iterate()` does the walking for you and yields one file at a time, requesting each page when the loop reaches it:

```php
foreach ($client->files()->iterate(['limit' => 100]) as $file) {
    $file->filename;
}
```

`ids` (up to 100) fetches those files on one page. The old `after_id` and `before_id` cursors keep working: a list that pages with them goes out with the Files API's former beta header, which answers with `firstId`, `lastId` and `hasMore` as it always did. With a Managed Agents beta in `betas`, `scope_id` filters by [a session's files](./managed-agents.md#files-repositories-and-memory-stores), and the first one, `managed-agents-2026-04-01`, takes `after_id` and `before_id` itself.

## Retrieving metadata

`retrieveMetadata()` is a GET on a single file. Same response shape as upload:

```php
$file = $client->files()->retrieveMetadata('file_011CNha8iCJcU1wXNR6q4V8w');

$file->filename;     // 'document.pdf'
$file->mimeType;     // 'application/pdf'
$file->sizeBytes;    // 1024000
$file->downloadable; // false
```

For session-scoped files (created by the code execution tool or Skills API), `scope` tells you where it came from:

```php
$file->scope?->type; // 'session'
$file->scope?->id;   // 'session_01AbCdEfGhIjKlMnOpQrStUv'
```

## Downloading a file

Only files created by the [code execution tool](https://platform.claude.com/docs/en/agents-and-tools/tool-use/code-execution-tool), [Skills](https://platform.claude.com/docs/en/build-with-claude/skills-guide) or a [Managed Agents session](./managed-agents.md#files-repositories-and-memory-stores) can be downloaded. Files you upload yourself can't be read back. `downloadable` on the metadata tells you which is which.

`download()` returns the raw bytes as a string:

```php
$bytes = $client->files()->download('file_011CPMxVD3fHLUhvTqtsQA5w');

file_put_contents('output.png', $bytes);
```

For a large file, `downloadStream()` hands back a PSR-7 stream to read as you go, so the file never sits in memory whole:

```php
$stream = $client->files()->downloadStream('file_011CPMxVD3fHLUhvTqtsQA5w');
$out = fopen('output.png', 'wb');

while (! $stream->eof()) {
    fwrite($out, $stream->read(65536));
}
```

If the connection closes before the whole file is in, the read that reaches the end throws a `TransporterException`, as `download()` does, so you never keep half a file as if it were all of it. Delete what you've written when you catch it. The check needs the answer's `Content-Length`, which the API sends. A proxy that drops the header takes the check with it, so there compare what you read with the file's `sizeBytes`.

Under `ClientFake`, `downloadStream()` answers from `download()`'s queued responses and records a `download` call.

## Deleting a file

```php
$response = $client->files()->delete('file_011CNha8iCJcU1wXNR6q4V8w');

$response->id;   // 'file_011CNha8iCJcU1wXNR6q4V8w'
$response->type; // 'file_deleted'
```

Deletes are permanent. Files still being referenced in an in-flight Messages call may keep working briefly, but new requests using that `file_id` will fail with a 404.

## Errors to expect

The common ones, from the [Anthropic docs](https://platform.claude.com/docs/en/build-with-claude/files):

- `404` if the `file_id` doesn't exist or belongs to another workspace.
- `400` if you use the wrong block type for the file (e.g., image file inside a `document` block).
- `400` if the filename breaks the rules (1 to 255 characters, no `< > : " | ? * \ /` or control characters).
- `413` if the file is over 500 MB.
- `400` if your organization is over the 1 TB total.

All of these surface as `Anthropic\Exceptions\ErrorException` with the usual `message` and `type` on the payload.

## Rate limits

Anthropic caps file-related calls at roughly 500 per minute. Normal messages and token usage rate limits still apply on top.

File operations themselves (upload, list, retrieve, download, delete) are free. Tokens are only charged when the file is actually used inside a Messages call.

---

For the full API reference, see the [Files API guide](https://platform.claude.com/docs/en/build-with-claude/files) and the [Files endpoint reference](https://platform.claude.com/docs/en/api/files/list) on the Anthropic docs.
