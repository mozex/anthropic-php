<?php

declare(strict_types=1);

use Anthropic\Responses\Files\FileListResponse;
use Anthropic\Responses\Files\FileResponse;
use Anthropic\Responses\Meta\MetaInformation;

test('from', function () {
    $result = FileListResponse::from(fileListResponse(), meta());

    expect($result)
        ->toBeInstanceOf(FileListResponse::class)
        ->data->toBeArray()->toHaveCount(1)
        ->data->each->toBeInstanceOf(FileResponse::class)
        ->firstId->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->lastId->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->hasMore->toBeFalse()
        ->meta()->toBeInstanceOf(MetaInformation::class);
});

test('from empty list', function () {
    $result = FileListResponse::from([
        'data' => [],
        'first_id' => null,
        'last_id' => null,
        'has_more' => false,
    ], meta());

    expect($result)
        ->data->toBe([])
        ->firstId->toBeNull()
        ->lastId->toBeNull()
        ->hasMore->toBeFalse();
});

test('a page without the beta\'s cursors reads as a GA page, its ids from its files', function () {
    $result = FileListResponse::from([
        'data' => [fileResponse()],
    ], meta());

    expect($result)
        ->firstId->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->lastId->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->hasMore->toBeFalse()
        ->nextPage->toBeNull();
});

test('a cursor field the page sends is kept, the missing ones filled', function () {
    // composed: a GA fixture faked with the beta's first_id
    $result = FileListResponse::fake(['first_id' => 'file_011CPMxVD3fHLUhvTqtsQA5w']);

    expect($result)
        ->firstId->toBe('file_011CPMxVD3fHLUhvTqtsQA5w')
        ->lastId->toBe($result->data[0]->id)
        ->hasMore->toBeFalse();
});

test('as array accessible', function () {
    $result = FileListResponse::from(fileListResponse(), meta());

    expect(isset($result['data']))->toBeTrue();
    expect($result['first_id'])->toBe('file_011CNha8iCJcU1wXNR6q4V8w');
});

test('to array', function () {
    $result = FileListResponse::from(fileListResponse(), meta());

    expect($result->toArray())
        ->toBeArray()
        ->toBe(fileListResponse());
});

test('fake', function () {
    $response = FileListResponse::fake();

    expect($response)
        ->toBeInstanceOf(FileListResponse::class)
        ->data->toHaveCount(1)
        ->data->each->toBeInstanceOf(FileResponse::class)
        ->hasMore->toBeFalse();
});

test('a GA page fills the old fields from its files and its next_page, keeping its own keys', function () {
    // the GA list reference's example
    $page = FileListResponse::from(json_decode('{"data":[{"id":"file_011CNha8iCJcU1wXNR6q4V8w","created_at":"2025-04-15T18:37:24.100435Z","filename":"document.pdf","mime_type":"application/pdf","size_bytes":102400,"type":"file","downloadable":false,"expires_at":"2025-05-15T18:37:24.100435Z"}],"next_page":"next_page"}', true), MetaInformation::from([]));
    $last = FileListResponse::from(['data' => [], 'next_page' => null], MetaInformation::from([]));

    expect($page->nextPage)->toBe('next_page')
        ->and($page->hasMore)->toBeTrue()
        ->and($page->firstId)->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->and($page->lastId)->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->and($page->data[0]->expiresAt)->toBe('2025-05-15T18:37:24.100435Z')
        ->and($page->toArray()['next_page'])->toBe('next_page')
        ->and($page->toArray()['data'][0]['expires_at'])->toBe('2025-05-15T18:37:24.100435Z')
        ->and($last->hasMore)->toBeFalse()
        ->and($last->firstId)->toBeNull()
        ->and(FileListResponse::from($page->toArray(), MetaInformation::from([]))->toArray())->toBe($page->toArray())
        // a beta page keeps its own cursors and gains no next_page, nor a file its expires_at
        ->and(FileListResponse::from(fileListResponse(), MetaInformation::from([]))->toArray())->not->toHaveKey('next_page')
        ->and(FileResponse::from(fileResponse(), MetaInformation::from([]))->toArray())->not->toHaveKey('expires_at');
});
