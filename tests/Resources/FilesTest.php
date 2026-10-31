<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Contracts\TransporterContract;
use Anthropic\Resources\Files;
use Anthropic\Responses\Files\DeletedFileResponse;
use Anthropic\Responses\Files\FileListResponse;
use Anthropic\Responses\Files\FileResponse;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\ClientFake;
use Anthropic\ValueObjects\ApiKey;
use Anthropic\ValueObjects\Transporter\BaseUri;
use Anthropic\ValueObjects\Transporter\Headers;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\QueryParams;
use Anthropic\ValueObjects\Transporter\Response;

test('upload', function () {
    $client = mockClient(
        'POST',
        'files',
        [],
        Response::from(fileResponse(), metaHeaders()),
        validateParams: false,
    );

    $handle = fopen('php://memory', 'r+');
    fwrite($handle, 'PDF-CONTENTS');
    rewind($handle);

    $result = $client->files()->upload([
        'file' => $handle,
    ]);

    expect($result)
        ->toBeInstanceOf(FileResponse::class)
        ->id->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->type->toBe('file')
        ->filename->toBe('document.pdf')
        ->mimeType->toBe('application/pdf')
        ->sizeBytes->toBe(1024000)
        ->createdAt->toBe('2025-01-01T00:00:00Z')
        ->downloadable->toBeFalse()
        ->scope->toBeNull();

    expect($result->meta())
        ->toBeInstanceOf(MetaInformation::class);
});

test('list', function () {
    $client = mockClient(
        'GET',
        'files',
        [],
        Response::from(fileListResponse(), metaHeaders()),
        validateParams: false,
    );

    $result = $client->files()->list();

    expect($result)
        ->toBeInstanceOf(FileListResponse::class)
        ->data->toBeArray()->toHaveCount(1)
        ->data->each->toBeInstanceOf(FileResponse::class)
        ->firstId->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->lastId->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->hasMore->toBeFalse();

    expect($result->meta())
        ->toBeInstanceOf(MetaInformation::class);
});

test('list with pagination parameters', function () {
    $client = mockClient(
        'GET',
        'files',
        ['limit' => 5, 'after_id' => 'file_011CNha8iCJcU1wXNR6q4V8w'],
        Response::from(fileListResponse(), metaHeaders()),
    );

    $result = $client->files()->list([
        'limit' => 5,
        'after_id' => 'file_011CNha8iCJcU1wXNR6q4V8w',
    ]);

    expect($result)->toBeInstanceOf(FileListResponse::class);
});

test('retrieve metadata', function () {
    $client = mockClient(
        'GET',
        'files/file_011CNha8iCJcU1wXNR6q4V8w',
        [],
        Response::from(fileResponse(), metaHeaders()),
    );

    $result = $client->files()->retrieveMetadata('file_011CNha8iCJcU1wXNR6q4V8w');

    expect($result)
        ->toBeInstanceOf(FileResponse::class)
        ->id->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->filename->toBe('document.pdf')
        ->mimeType->toBe('application/pdf');

    expect($result->meta())
        ->toBeInstanceOf(MetaInformation::class);
});

test('retrieve metadata with scope', function () {
    $client = mockClient(
        'GET',
        'files/file_011CNha8iCJcU1wXNR6q4V8w',
        [],
        Response::from(fileScopedResponse(), metaHeaders()),
    );

    $result = $client->files()->retrieveMetadata('file_011CNha8iCJcU1wXNR6q4V8w');

    expect($result->scope)
        ->not->toBeNull()
        ->id->toBe('session_01AbCdEfGhIjKlMnOpQrStUv')
        ->type->toBe('session');
});

test('download', function () {
    $client = mockContentClient(
        'GET',
        'files/file_011CPMxVD3fHLUhvTqtsQA5w/content',
        [],
        'raw-file-bytes',
    );

    $result = $client->files()->download('file_011CPMxVD3fHLUhvTqtsQA5w');

    expect($result)->toBe('raw-file-bytes');
});

test('delete', function () {
    $client = mockClient(
        'DELETE',
        'files/file_011CNha8iCJcU1wXNR6q4V8w',
        [],
        Response::from(deletedFileResponse(), metaHeaders()),
    );

    $result = $client->files()->delete('file_011CNha8iCJcU1wXNR6q4V8w');

    expect($result)
        ->toBeInstanceOf(DeletedFileResponse::class)
        ->id->toBe('file_011CNha8iCJcU1wXNR6q4V8w')
        ->type->toBe('file_deleted');

    expect($result->meta())
        ->toBeInstanceOf(MetaInformation::class);
});

test('every files method goes out on the GA API, with no beta header', function (
    string $transporterMethod,
    Closure $invoke,
    Closure $responseFactory,
) {
    $transporter = Mockery::mock(TransporterContract::class);

    $response = $responseFactory();

    $capturedPayload = null;
    $transporter->shouldReceive($transporterMethod)
        ->once()
        ->andReturnUsing(function (Payload $payload) use (&$capturedPayload, $response) {
            $capturedPayload = $payload;

            return $response;
        });

    $client = new Client($transporter);

    $invoke($client);

    $request = $capturedPayload->toRequest(
        BaseUri::from('api.anthropic.com/v1'),
        Headers::withAuthorization(ApiKey::from('foo')),
        QueryParams::create(),
    );

    expect($request->hasHeader('anthropic-beta'))->toBeFalse();
})->with([
    'upload' => [
        'requestObject',
        fn (Client $client) => $client->files()->upload(['file' => 'bytes']),
        fn () => Response::from(fileResponse(), metaHeaders()),
    ],
    'list' => [
        'requestObject',
        fn (Client $client) => $client->files()->list(),
        fn () => Response::from(fileListResponse(), metaHeaders()),
    ],
    'retrieveMetadata' => [
        'requestObject',
        fn (Client $client) => $client->files()->retrieveMetadata('file_011CNha8iCJcU1wXNR6q4V8w'),
        fn () => Response::from(fileResponse(), metaHeaders()),
    ],
    'download' => [
        'requestContent',
        fn (Client $client) => $client->files()->download('file_011CPMxVD3fHLUhvTqtsQA5w'),
        fn () => 'raw-file-bytes',
    ],
    'delete' => [
        'requestObject',
        fn (Client $client) => $client->files()->delete('file_011CNha8iCJcU1wXNR6q4V8w'),
        fn () => Response::from(deletedFileResponse(), metaHeaders()),
    ],
]);

test('a list paging with before_id or after_id goes out with the old beta, unless a Managed Agents beta takes them', function (array $parameters, string $betas) {
    $transporter = Mockery::mock(TransporterContract::class);

    $capturedPayload = null;
    $transporter->shouldReceive('requestObject')
        ->once()
        ->andReturnUsing(function (Payload $payload) use (&$capturedPayload) {
            $capturedPayload = $payload;

            return Response::from(fileListResponse(), metaHeaders());
        });

    (new Client($transporter))->files()->list($parameters);

    $request = $capturedPayload->toRequest(
        BaseUri::from('api.anthropic.com/v1'),
        Headers::withAuthorization(ApiKey::from('foo')),
        QueryParams::create(),
    );

    expect($request->getHeaderLine('anthropic-beta'))->toBe($betas);
})->with([
    // composed: the session and page cursors, in the shapes the reference names (`sesn_`, `page_`)
    'after_id' => [['after_id' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'betas' => ['extended-cache-ttl-2025-04-11']], 'extended-cache-ttl-2025-04-11,files-api-2025-04-14'],
    'before_id' => [['before_id' => 'file_011CNha8iCJcU1wXNR6q4V8w'], 'files-api-2025-04-14'],
    'a Managed Agents beta' => [['after_id' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'scope_id' => 'sesn_011CZkZAtmR3yMPDzynEDxu7', 'betas' => ['managed-agents-2026-04-01']], 'managed-agents-2026-04-01'],
    'the old beta already' => [['after_id' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'betas' => ['files-api-2025-04-14']], 'files-api-2025-04-14'],
    'a page cursor' => [['page' => 'page_MjAyNS0wNS0xNFQwMDowMDowMFo=', 'betas' => ['extended-cache-ttl-2025-04-11']], 'extended-cache-ttl-2025-04-11'],
]);

test('downloadStream() hands back the body as a stream, and the fake answers it from download()', function () {
    // composed: a file's bytes
    $transporter = Mockery::mock(TransporterContract::class);
    $transporter->shouldReceive('requestStream')
        ->once()
        ->withArgs(fn (Payload $payload): bool => str_ends_with((string) $payload->toRequest(BaseUri::from('api.anthropic.com/v1'), Headers::withAuthorization(ApiKey::from('foo')), QueryParams::create())->getUri(), 'files/file_011CNha8iCJcU1wXNR6q4V8w/content'))
        ->andReturn(new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/octet-stream'], 'chart bytes'));

    $stream = (new Client($transporter))->files()->downloadStream('file_011CNha8iCJcU1wXNR6q4V8w');
    $fake = new ClientFake(['chart bytes']);

    expect((string) $stream)->toBe('chart bytes')
        ->and((string) $fake->files()->downloadStream('file_011CNha8iCJcU1wXNR6q4V8w'))->toBe('chart bytes');

    $fake->assertSent(Files::class, fn (string $method, string $fileId): bool => $method === 'download' && $fileId === 'file_011CNha8iCJcU1wXNR6q4V8w');
});
