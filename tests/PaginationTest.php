<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Resources\Batches;
use Anthropic\Resources\Files;
use Anthropic\Resources\Models;
use Anthropic\Responses\Batches\BatchListResponse;
use Anthropic\Responses\Batches\BatchResponse;
use Anthropic\Responses\Files\FileListResponse;
use Anthropic\Responses\Files\FileResponse;
use Anthropic\Responses\Models\ListResponse;
use Anthropic\Responses\Models\RetrieveResponse;
use Anthropic\Testing\ClientFake;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A client over a mocked Guzzle client that answers with the given pages and records every request.
 *
 * @param  array<int, array{request: RequestInterface}>  $history
 * @param  array<int, array<string, mixed>>  $pages
 */
function pagingClient(array &$history, array ...$pages): Client
{
    $stack = HandlerStack::create(new MockHandler(array_map(
        fn (array $page): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode($page)),
        $pages,
    )));
    $stack->push(Middleware::history($history));

    return Anthropic::factory()->withApiKey('foo')->withHttpClient(new GuzzleClient(['handler' => $stack]))->make();
}

/**
 * A cursor kept as an object, as a framework's string class would hold it.
 */
class PagingCursor implements Stringable
{
    public function __construct(private readonly string $cursor) {}

    public function __toString(): string
    {
        return $this->cursor;
    }
}

/**
 * The fixture's two models as the last page. Composed: the fixture says there's more.
 *
 * @return array<string, mixed>
 */
function pagingLastModels(): array
{
    return [...modelList(), 'has_more' => false];
}

/**
 * @param  array<int, array{request: RequestInterface}>  $history
 * @return list<string>
 */
function pagingQueries(array $history): array
{
    return array_map(fn (array $entry): string => $entry['request']->getUri()->getQuery(), $history);
}

test('models are walked page by page, following last_id', function () {
    $history = [];
    $client = pagingClient($history, json_decode(modelsListDocsExample(), true), pagingLastModels());

    $models = iterator_to_array($client->models()->iterate(['limit' => 1, 'lifecycle' => ['active']]));

    expect(array_keys($models))->toBe([0, 1, 2])
        ->and(array_map(fn (RetrieveResponse $model): string => $model->id, $models))->toBe(['claude-opus-5-5', 'claude-sonnet-4-6', 'claude-haiku-4-5'])
        // the other parameters carry over to every page
        ->and(pagingQueries($history))->toBe(['limit=1&lifecycle%5B%5D=active', 'limit=1&lifecycle%5B%5D=active&after_id=last_id']);
});

test('a walk that starts with before_id goes backwards, following first_id', function () {
    $history = [];
    $client = pagingClient($history, json_decode(modelsListDocsExample(), true), pagingLastModels());

    iterator_to_array($client->models()->iterate(['before_id' => 'claude-haiku-4-5']));

    expect(pagingQueries($history))->toBe(['before_id=claude-haiku-4-5', 'before_id=first_id']);
});

test('batches are walked page by page', function () {
    $history = [];
    // composed: the docs list example with has_more set
    $client = pagingClient($history, [...batchListResponse(), 'has_more' => true], batchListResponse());

    $batches = iterator_to_array($client->batches()->iterate());

    expect($batches)->toHaveCount(4)
        ->each->toBeInstanceOf(BatchResponse::class)
        ->and(pagingQueries($history))->toBe(['', 'after_id=msgbatch_07V2nm5PqB3bP8szLgTmn1EG']);
});

test('files are walked on the id cursor the Files beta answers with', function () {
    $history = [];
    // composed: the list fixture with has_more set
    $client = pagingClient($history, [...fileListResponse(), 'has_more' => true], fileListResponse());

    $files = iterator_to_array($client->files()->iterate());

    expect($files)->toHaveCount(2)
        ->each->toBeInstanceOf(FileResponse::class)
        ->and(pagingQueries($history))->toBe(['', 'after_id=file_011CNha8iCJcU1wXNR6q4V8w'])
        ->and($history[1]['request']->getHeaderLine('anthropic-beta'))->toBe('files-api-2025-04-14');
});

test('a page cursor is followed through next_page', function () {
    $history = [];
    // composed: the last page, whose next_page is null
    $client = pagingClient($history, fileListGaDocsExample(), [...fileListGaDocsExample(), 'next_page' => null]);

    $files = iterator_to_array($client->files()->iterate(['limit' => 1]));

    expect($files)->toHaveCount(2)
        ->and(pagingQueries($history))->toBe(['limit=1', 'limit=1&page=next_page']);
});

test('the walk stops on the last page', function (array $page) {
    $history = [];
    $client = pagingClient($history, $page, pagingLastModels());

    iterator_to_array($client->models()->iterate());

    expect($history)->toHaveCount(1);
})->with([
    'has_more false' => [pagingLastModels()],
    // composed: a last page that hands back a cursor all the same
    'has_more false beside a last_id' => [[...json_decode(modelsListDocsExample(), true), 'has_more' => false]],
]);

test('an empty page that says there is more doesn\'t end the walk', function (Closure $walk, array $page, string $query) {
    $history = [];
    $client = pagingClient($history, $page, [...$page, 'data' => [], 'has_more' => false, 'next_page' => null]);

    expect(iterator_to_array($walk($client)))->toBe([])
        ->and(pagingQueries($history))->toBe(['', $query]);
})->with([
    // composed: pages no docs example shows
    'on the id cursor' => [fn (Client $client) => $client->models()->iterate(), ['data' => [], 'has_more' => true, 'first_id' => 'first_id', 'last_id' => 'last_id'], 'after_id=last_id'],
    'on next_page' => [fn (Client $client) => $client->files()->iterate(), ['data' => [], 'next_page' => 'next_page'], 'page=next_page'],
]);

test('a page that says there is more without a new cursor gives its items, then throws', function (Closure $walk, array $page) {
    $history = $items = [];
    $client = pagingClient($history, $page, pagingLastModels());

    expect(function () use ($walk, $client, &$items) {
        foreach ($walk($client) as $item) {
            $items[] = $item;
        }
    })->toThrow(RuntimeException::class, 'gives no new cursor');

    expect($items)->toHaveCount(count($page['data']))
        ->and($history)->toHaveCount(1);
})->with([
    // composed: pages no docs example shows
    'no last_id' => [fn (Client $client) => $client->models()->iterate(), [...json_decode(modelsListDocsExample(), true), 'last_id' => null]],
    'an empty page without cursors' => [fn (Client $client) => $client->models()->iterate(), ['data' => [], 'has_more' => true, 'first_id' => null, 'last_id' => null]],
    'the after_id just sent' => [fn (Client $client) => $client->files()->iterate(['after_id' => 'file_011CNha8iCJcU1wXNR6q4V8w']), [...fileListResponse(), 'has_more' => true]],
    'the page just sent' => [fn (Client $client) => $client->files()->iterate(['page' => 'next_page']), fileListGaDocsExample()],
    'the page just sent, given as a Stringable' => [fn (Client $client) => $client->files()->iterate(['page' => new PagingCursor('next_page')]), fileListGaDocsExample()],
    'the page just sent, on a list without has_more' => [fn (Client $client) => $client->organization()->serviceAccounts()->iterate(['page' => 'next_page']), json_decode(organizationDocsExamples()['service account list'], true)],
    'a null next_page beside has_more' => [fn (Client $client) => $client->organization()->analytics()->cost()->iterate(['starting_at' => '2026-09-01T00:00:00Z']), [...json_decode(usageCostDocsExamples()['analytics cost'], true), 'next_page' => null]],
]);

test('a page that hands back the cursor it was sent for but says it is the last ends the walk', function () {
    $history = [];
    // composed: an answer that hands back the cursor it was given
    $client = pagingClient($history, [...json_decode(usageCostDocsExamples()['analytics cost'], true), 'has_more' => false], pagingLastModels());

    expect(iterator_to_array($client->organization()->analytics()->cost()->iterate(['starting_at' => '2026-09-01T00:00:00Z', 'page' => 'next_page'])))->toHaveCount(1)
        ->and($history)->toHaveCount(1);
});

test('a before_id given as a Stringable walks backwards too', function () {
    $history = [];
    $client = pagingClient($history, json_decode(modelsListDocsExample(), true), pagingLastModels());

    iterator_to_array($client->models()->iterate(['before_id' => new PagingCursor('claude-haiku-4-5')]));

    expect(pagingQueries($history))->toBe(['before_id=claude-haiku-4-5', 'before_id=first_id']);
});

test('a walk that starts with after_id keeps to it on a page that also sends next_page', function () {
    $history = [];
    // composed: the Managed Agents compatibility page, with the beta's cursors beside next_page
    $client = pagingClient($history, [...fileListGaDocsExample(), 'has_more' => true, 'first_id' => 'file_011CNha8iCJcU1wXNR6q4V8w', 'last_id' => 'file_011CNha8iCJcU1wXNR6q4V8w'], ['data' => [], 'has_more' => false, 'first_id' => null, 'last_id' => null, 'next_page' => null]);

    iterator_to_array($client->files()->iterate(['after_id' => 'file_011CPMxVD3fHLUhvTqtsQA5w', 'betas' => ['managed-agents-2026-04-01']]));

    expect(pagingQueries($history))->toBe(['after_id=file_011CPMxVD3fHLUhvTqtsQA5w', 'after_id=file_011CNha8iCJcU1wXNR6q4V8w']);
});

test('a null after_id or before_id, which isn\'t sent, leaves the walk on next_page', function (string $name) {
    $history = [];
    $client = pagingClient($history, json_decode(organizationDocsExamples()['service account list'], true), json_decode(organizationLastCursorPage('service account list'), true));

    expect(iterator_to_array($client->organization()->serviceAccounts()->iterate([$name => null])))->toHaveCount(2)
        ->and(pagingQueries($history))->toBe(['', 'page=next_page']);
})->with(['after_id', 'before_id']);

test('an empty before_id walks forwards', function () {
    $history = [];
    $client = pagingClient($history, json_decode(modelsListDocsExample(), true), pagingLastModels());

    iterator_to_array($client->models()->iterate(['before_id' => '']));

    expect(pagingQueries($history))->toBe(['before_id=', 'before_id=&after_id=last_id']);
});

test('nothing is requested until the caller loops', function () {
    $history = [];
    $client = pagingClient($history, pagingLastModels());

    $models = $client->models()->iterate();

    expect($history)->toBe([]);

    foreach ($models as $model) {
        break;
    }

    expect($history)->toHaveCount(1);
});

test('the fakes walk their queued pages, recording each as a list request', function (string $resource, Closure $iterate, array $pages) {
    $fake = new ClientFake($pages);

    $items = iterator_to_array($iterate($fake));

    expect($items)->toHaveCount(2);

    $fake->assertSent($resource, 2);
    $fake->assertSent($resource, fn (string $method, array $parameters = []): bool => $method === 'list' && ($parameters['after_id'] ?? $parameters['page'] ?? null) === 'next_cursor');
})->with([
    // composed: the fixtures with has_more and a cursor set, the Files one on the GA API's next_page
    'models' => [Models::class, fn (ClientFake $fake) => $fake->models()->iterate(), [ListResponse::fake(['has_more' => true, 'last_id' => 'next_cursor']), ListResponse::fake()]],
    'batches' => [Batches::class, fn (ClientFake $fake) => $fake->batches()->iterate(), [BatchListResponse::fake(['has_more' => true, 'last_id' => 'next_cursor']), BatchListResponse::fake()]],
    'files' => [Files::class, fn (ClientFake $fake) => $fake->files()->iterate(), [FileListResponse::fake(['next_page' => 'next_cursor']), FileListResponse::fake()]],
    'files faked on the beta\'s cursors' => [Files::class, fn (ClientFake $fake) => $fake->files()->iterate(), [FileListResponse::fake(['has_more' => true, 'last_id' => 'next_cursor']), FileListResponse::fake()]],
]);
