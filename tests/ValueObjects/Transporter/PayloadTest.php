<?php

declare(strict_types=1);

use Anthropic\Enums\Transporter\ContentType;
use Anthropic\Enums\Transporter\Method;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\ValueObjects\ApiKey;
use Anthropic\ValueObjects\Transporter\BaseUri;
use Anthropic\ValueObjects\Transporter\Headers;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\QueryParams;
use Psr\Http\Message\RequestInterface;

enum PayloadTestRole
{
    case Developer;
}

class PayloadTestFilter
{
    /**
     * @param  list<string>  $ids
     */
    public function __construct(public bool $on, public array $ids, public DateTimeInterface $since) {}
}

it('has a method', function () {
    $payload = Payload::create('models', []);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'))->withContentType(ContentType::JSON);
    $queryParams = QueryParams::create();

    expect($payload->toRequest($baseUri, $headers, $queryParams)->getMethod())->toBe('POST');
});

it('has a uri', function () {
    $payload = Payload::list('models');

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'))->withContentType(ContentType::JSON);
    $queryParams = QueryParams::create()
        ->withParam('foo', 'bar')
        ->withParam('baz', 'qux');

    $uri = $payload->toRequest($baseUri, $headers, $queryParams)->getUri();

    expect($uri->getHost())->toBe('api.anthropic.com')
        ->and($uri->getScheme())->toBe('https')
        ->and($uri->getPath())->toBe('/v1/models')
        ->and($uri->getQuery())->toBe('foo=bar&baz=qux');
});

test('get verb does not have a body', function () {
    $payload = Payload::list('models');

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'))->withContentType(ContentType::JSON);
    $queryParams = QueryParams::create();

    expect($payload->toRequest($baseUri, $headers, $queryParams)->getBody()->getContents())->toBe('');
});

test('post verb has a body', function () {
    $payload = Payload::create('models', [
        'name' => 'test',
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'))->withContentType(ContentType::JSON);
    $queryParams = QueryParams::create();

    expect($payload->toRequest($baseUri, $headers, $queryParams)->getBody()->getContents())->toBe(json_encode([
        'name' => 'test',
    ]));
});

test('a float stays one in the messages, as Claude wrote it in a tool input, and only there', function () {
    $parameters = ['max_tokens' => ceil(249.2), 'messages' => [['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'scale', 'input' => ['ratio' => 2.0, 'count' => 2]]]]], 'thinking' => ['budget_tokens' => 1024.0], 'system' => 'Zürich / 1'];
    $request = Payload::create('messages', $parameters)
        ->toRequest(BaseUri::from('api.anthropic.com/v1'), Headers::withAuthorization(ApiKey::from('foo')), QueryParams::create());

    // the API refuses `250.0` for an integer
    expect($request->getBody()->getContents())->toBe('{"max_tokens":250,"messages":[{"role":"assistant","content":[{"type":"tool_use","id":"toolu_01","name":"scale","input":{"ratio":2.0,"count":2}}]}],"thinking":{"budget_tokens":1024},"system":"Zürich \/ 1"}');
});

test('betas in create params become an anthropic-beta header and are stripped from the body', function () {
    $payload = Payload::create('messages', [
        'model' => 'claude-opus-4-6',
        'betas' => ['files-api-2025-04-14', 'extended-cache-ttl-2025-04-11'],
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))
        ->toBe('files-api-2025-04-14,extended-cache-ttl-2025-04-11');

    expect($request->getBody()->getContents())
        ->toBe(json_encode(['model' => 'claude-opus-4-6']));
});

test('betas in list params become a header and do not leak into the query string', function () {
    $payload = Payload::list('messages/batches', [
        'limit' => 10,
        'betas' => ['message-batches-2024-09-24'],
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))->toBe('message-batches-2024-09-24');
    expect($request->getUri()->getQuery())->toBe('limit=10');
});

test('betas in retrieve params become a header', function () {
    $payload = Payload::retrieve('files', 'file_123', '', [
        'betas' => ['files-api-2025-04-14'],
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))->toBe('files-api-2025-04-14');
    expect($request->getUri()->getQuery())->toBe('');
});

test('betas in upload params become a header and are stripped from the multipart body', function () {
    $payload = Payload::upload('files', [
        'file' => 'bytes',
        'betas' => ['files-api-2025-04-14'],
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))->toBe('files-api-2025-04-14');
    expect($request->getBody()->getContents())->not->toContain('files-api-2025-04-14');
});

test('withBetas merges with betas already extracted from parameters, de-duplicating', function () {
    $payload = Payload::create('files', [
        'betas' => ['files-api-2025-04-14'],
    ])->withBetas(['files-api-2025-04-14', 'extended-cache-ttl-2025-04-11']);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))
        ->toBe('files-api-2025-04-14,extended-cache-ttl-2025-04-11');
});

test('per-request betas merge with a globally configured anthropic-beta header', function () {
    $payload = Payload::create('messages', [
        'betas' => ['files-api-2025-04-14'],
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'))
        ->withCustomHeader('anthropic-beta', 'interleaved-thinking-2025-05-14');
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))
        ->toBe('interleaved-thinking-2025-05-14,files-api-2025-04-14');
});

test('duplicate betas across global header and per-request are de-duplicated', function () {
    $payload = Payload::create('messages', [
        'betas' => ['files-api-2025-04-14', 'interleaved-thinking-2025-05-14'],
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'))
        ->withCustomHeader('anthropic-beta', 'interleaved-thinking-2025-05-14');
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))
        ->toBe('interleaved-thinking-2025-05-14,files-api-2025-04-14');
});

test('empty betas array is a no-op and the anthropic-beta header is not set', function () {
    $payload = Payload::create('messages', [
        'model' => 'claude-opus-4-6',
        'betas' => [],
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->hasHeader('anthropic-beta'))->toBeFalse();
    expect($request->getBody()->getContents())
        ->toBe(json_encode(['model' => 'claude-opus-4-6']));
});

test('non-string beta entries are ignored', function () {
    $payload = Payload::create('messages', [
        'betas' => ['files-api-2025-04-14', 42, null, '', '  '],
    ]);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))->toBe('files-api-2025-04-14');
});

test('withBetas on a payload with no user-provided betas still sets the header', function () {
    $payload = Payload::create('files', [])
        ->withBetas(['files-api-2025-04-14']);

    $baseUri = BaseUri::from('api.anthropic.com/v1');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $request = $payload->toRequest($baseUri, $headers, $queryParams);

    expect($request->getHeaderLine('anthropic-beta'))->toBe('files-api-2025-04-14');
});

/**
 * The request a payload builds against the default base URI and a key.
 */
function payloadRequest(Payload $payload, ?QueryParams $queryParams = null): RequestInterface
{
    return $payload->toRequest(BaseUri::from('api.anthropic.com/v1'), Headers::withAuthorization(ApiKey::from('foo')), $queryParams ?? QueryParams::create());
}

test('a list parameter goes into the query as key[]= once per value', function () {
    expect(payloadRequest(Payload::list('models', ['lifecycle' => ['retired']]))->getUri()->getQuery())->toBe('lifecycle%5B%5D=retired')
        ->and(payloadRequest(Payload::list('models', ['lifecycle' => ['active', 'deprecated'], 'limit' => 2]))->getUri()->getQuery())
        ->toBe('lifecycle%5B%5D=active&lifecycle%5B%5D=deprecated&limit=2')
        // array_filter() leaves gaps in the keys
        ->and(payloadRequest(Payload::list('models', ['lifecycle' => [0 => 'active', 2 => 'retired']]))->getUri()->getQuery())
        ->toBe('lifecycle%5B%5D=active&lifecycle%5B%5D=retired');
});

test('a list may carry the name the API reference gives it, and a collection is a list', function (mixed $roles, string $key) {
    expect(payloadRequest(Payload::list('organizations/users', [$key => $roles]))->getUri()->getQuery())
        ->toBe('roles%5B%5D=developer&roles%5B%5D=billing');
})->with([
    'roles[]' => [['developer', 'billing'], 'roles[]'],
    'an ArrayObject' => [new ArrayObject(['developer', 'billing']), 'roles'],
    'a collection with a text form of its own' => [new class(['developer', 'billing']) extends ArrayIterator implements Stringable
    {
        public function __toString(): string
        {
            return '["developer","billing"]';
        }
    }, 'roles'],
]);

test('a collection keeps the names it has, and every value of generators joined together', function () {
    $joined = function () {
        yield from ['developer', 'billing'];
        yield from ['admin'];
    };

    expect(payloadRequest(Payload::list('organizations/users', ['roles' => $joined()]))->getUri()->getQuery())
        ->toBe('roles%5B%5D=developer&roles%5B%5D=billing&roles%5B%5D=admin')
        ->and(payloadRequest(Payload::raw('GET', 'skills', ['filter' => new ArrayObject(['name' => 'a'])]))->getUri()->getQuery())
        ->toBe('filter%5Bname%5D=a');
});

test('a value with a text of its own goes into the query as that text, alone or in a list', function () {
    $stringable = new class implements Stringable
    {
        public function __toString(): string
        {
            return 'user@example.com';
        }
    };
    // as Carbon has one, without the time zone
    $date = new class('2026-10-29T00:00:00Z') extends DateTimeImmutable implements Stringable
    {
        public function __toString(): string
        {
            return '2026-10-29 00:00:00';
        }
    };

    foreach ([
        'user%40example.com' => $stringable,
        'GET' => Method::GET,
        '2026-10-29T00%3A00%3A00%2B00%3A00' => $date,
        '2026-10-30T00%3A00%3A00%2B00%3A00' => new DateTimeImmutable('2026-10-30T00:00:00Z'),
    ] as $text => $value) {
        expect(payloadRequest(Payload::list('organizations/users', ['email' => $value]))->getUri()->getQuery())->toBe('email='.$text)
            ->and(payloadRequest(Payload::list('organizations/users', ['roles' => [$value]]))->getUri()->getQuery())->toBe('roles%5B%5D='.$text);
    }
});

test('an object the query would leave out throws, so a filter never goes missing', function () {
    $hidden = new class
    {
        protected string $email = 'user@example.com';
    };

    foreach ([$hidden, PayloadTestRole::Developer, fn (): string => 'user@example.com'] as $value) {
        expect(fn () => payloadRequest(Payload::list('organizations/users', ['email' => $value])))
            ->toThrow(InvalidArgumentException::class, "The query parameter [email] can't be sent as a ".get_debug_type($value))
            ->and(fn () => payloadRequest(Payload::list('organizations/users', ['roles' => ['developer', $value]])))
            ->toThrow(InvalidArgumentException::class, 'The query parameter [roles[]]');
    }
});

test('null and an empty list are left out of the query, and an object with public properties is a map', function () {
    expect(payloadRequest(Payload::list('organizations/users', ['email' => null, 'roles' => [], 'limit' => 5]))->getUri()->getQuery())->toBe('limit=5')
        ->and(payloadRequest(Payload::raw('GET', 'skills', ['filter' => (object) ['name' => 'a'], 'empty' => new stdClass]))->getUri()->getQuery())->toBe('filter%5Bname%5D=a');
});

test('a map of lists goes into the query as the analytics reference writes its tags filter', function (mixed $tags, string $query) {
    expect(urldecode(payloadRequest(Payload::list('organizations/analytics/usage', ['tags' => $tags]))->getUri()->getQuery()))->toBe($query);
})->with([
    'the reference\'s' => [['claude_project' => ['cost_code' => ['CC4410']]], 'tags[claude_project][cost_code][]=CC4410'],
    'two values' => [['claude_project' => ['cost_code' => ['CC4410', 'CC4411']]], 'tags[claude_project][cost_code][]=CC4410&tags[claude_project][cost_code][]=CC4411'],
    // usage with no value for the key
    'an empty value' => [['claude_apps' => ['cost_code' => ['']]], 'tags[claude_apps][cost_code][]='],
    'a key of digits' => [['claude_project' => ['2026' => ['x']]], 'tags[claude_project][2026][]=x'],
    'gaps, as array_filter() leaves them' => [['claude_project' => ['cost_code' => [1 => 'CC4410', 3 => 'CC4411']]], 'tags[claude_project][cost_code][]=CC4410&tags[claude_project][cost_code][]=CC4411'],
    'a collection' => [['claude_project' => ['cost_code' => new ArrayObject(['CC4410'])]], 'tags[claude_project][cost_code][]=CC4410'],
    'a collection keyed by digits' => [['claude_project' => new ArrayObject(['2026' => ['x']])], 'tags[claude_project][2026][]=x'],
    'decoded JSON' => [json_decode('{"claude_project":{"cost_code":["CC4410"]}}'), 'tags[claude_project][cost_code][]=CC4410'],
    'nothing to filter by' => [['claude_project' => ['cost_code' => [], 'team' => null]], ''],
]);

test('a value inside a map or a nested list goes into the query as one at the top does', function () {
    // composed: no other endpoint takes a map today
    $query = fn (mixed $filter): string => urldecode(payloadRequest(Payload::raw('GET', 'files', ['filter' => $filter]))->getUri()->getQuery());

    expect($query(['on' => true, 'off' => false, 'since' => new DateTimeImmutable('2026-10-30T00:00:00Z'), 'method' => Method::GET]))
        ->toBe('filter[on]=true&filter[off]=false&filter[since]=2026-10-30T00:00:00+00:00&filter[method]=GET')
        // each map's fields stay together
        ->and($query(['any' => [['x' => 1, 'y' => 2], ['x' => 3]]]))->toBe('filter[any][0][x]=1&filter[any][0][y]=2&filter[any][1][x]=3')
        ->and($query([['x' => 1], ['x' => 2]]))->toBe('filter[][x]=1&filter[][x]=2')
        // as released, with the gaps array_filter() leaves too
        ->and($query([1 => ['x' => 1], 3 => ['x' => 2]]))->toBe('filter[][x]=1&filter[][x]=2')
        ->and($query(new PayloadTestFilter(true, ['a', 'b'], new DateTimeImmutable('2026-10-30T00:00:00Z'))))->toBe('filter[on]=true&filter[ids][]=a&filter[ids][]=b&filter[since]=2026-10-30T00:00:00+00:00')
        ->and(fn () => $query(['role' => PayloadTestRole::Developer]))->toThrow(InvalidArgumentException::class, 'The query parameter [filter[role]]');
});

test('an object that holds itself doesn\'t loop', function () {
    $node = new stdClass;
    $node->name = 'a';
    $node->self = $node;

    expect(urldecode(payloadRequest(Payload::raw('GET', 'files', ['filter' => $node]))->getUri()->getQuery()))->toBe('filter[name]=a');
});

test('a date keeps its fraction of a second in the query, and gains none', function () {
    $query = fn (string $date): string => urldecode(payloadRequest(Payload::list('organizations/analytics/usage', ['starting_at' => new DateTimeImmutable($date)]))->getUri()->getQuery());

    expect($query('2026-09-01T00:00:00.123456Z'))->toBe('starting_at=2026-09-01T00:00:00.123456+00:00')
        ->and($query('2026-09-01T00:00:00Z'))->toBe('starting_at=2026-09-01T00:00:00+00:00');
});

test('a boolean goes into the query as true or false, alone or in a list, as the official SDKs send it', function () {
    // the workspaces guide's list, then the rate limits guide's include_inherited
    expect(payloadRequest(Payload::list('organizations/workspaces', ['limit' => 10, 'include_archived' => false]))->getUri()->getQuery())
        ->toBe('limit=10&include_archived=false')
        ->and(payloadRequest(Payload::list('organizations/workspaces/wrkspc_01JwQvzr7rXLA5AGx3HKfFUJ/rate_limits', ['include_inherited' => true]))->getUri()->getQuery())
        ->toBe('include_inherited=true')
        // composed: no list filter takes a list of booleans today
        ->and(payloadRequest(Payload::list('models', ['flags' => [true, false]]))->getUri()->getQuery())
        ->toBe('flags%5B%5D=true&flags%5B%5D=false')
        ->and(payloadRequest(Payload::raw('GET', 'organizations/workspaces', ['include_default' => true]))->getUri()->getQuery())
        ->toBe('include_default=true');
});

test('the query keeps the keys of a map, skips nulls and empty lists, and keeps the factory query params', function () {
    // composed: a map of plain values
    $request = payloadRequest(
        Payload::list('models', ['metadata' => ['team' => 'billing'], 'after_id' => null, 'lifecycle' => []]),
        QueryParams::create()->withParam('region', 'eu'),
    );

    expect($request->getUri()->getQuery())->toBe('region=eu&metadata%5Bteam%5D=billing');
});

test('a raw payload sends GET and DELETE parameters in the query and POST and PUT ones in a JSON body', function (string $method, string $query, string $body) {
    // composed: the Files list's parameters, sent with every method to show where they go
    $request = payloadRequest(Payload::raw($method, 'files', ['limit' => 2, 'ids' => ['file_011CNha8iCJcU1wXNR6q4V8w']]));

    expect($request->getMethod())->toBe($method)
        ->and($request->getUri()->getQuery())->toBe($query)
        ->and((string) $request->getBody())->toBe($body);
})->with([
    'GET' => ['GET', 'limit=2&ids%5B%5D=file_011CNha8iCJcU1wXNR6q4V8w', ''],
    'DELETE' => ['DELETE', 'limit=2&ids%5B%5D=file_011CNha8iCJcU1wXNR6q4V8w', ''],
    'POST' => ['POST', '', '{"limit":2,"ids":["file_011CNha8iCJcU1wXNR6q4V8w"]}'],
    'PUT' => ['PUT', '', '{"limit":2,"ids":["file_011CNha8iCJcU1wXNR6q4V8w"]}'],
]);

test('a raw path may start with a slash or /v1, as the API reference prints it', function (string $path) {
    expect(payloadRequest(Payload::raw('GET', $path))->getUri()->getPath())->toBe('/v1/models/claude-opus-5-5');
})->with(['models/claude-opus-5-5', '/models/claude-opus-5-5', '/v1/models/claude-opus-5-5', 'v1/models/claude-opus-5-5', ' /v1/models/claude-opus-5-5 ']);

test('a full URL in place of a raw path throws, and a bare v1 is the root', function () {
    expect(fn () => Payload::raw('GET', 'https://api.anthropic.com/v1/models'))->toThrow(InvalidArgumentException::class, 'is a URL')
        ->and(payloadRequest(Payload::raw('GET', '/v1'))->getUri()->getPath())->toBe('/v1/');
});

test('a raw path with a query of its own gets the parameters after it', function () {
    expect(payloadRequest(Payload::raw('GET', 'models?limit=1', ['after_id' => 'claude-opus-5-5']))->getUri()->getQuery())
        ->toBe('limit=1&after_id=claude-opus-5-5');
});

test('a raw payload takes the method in any case and rejects one the API has no use for', function () {
    expect(payloadRequest(Payload::raw('get', 'models'))->getMethod())->toBe('GET')
        ->and(fn () => Payload::raw('PATCH', 'models'))->toThrow(InvalidArgumentException::class, 'The method [PATCH]');
});

test('betas in raw params become a header', function () {
    $request = payloadRequest(Payload::raw('GET', 'skills', ['source' => 'custom', 'betas' => ['skills-2025-10-02']]));

    expect($request->getHeaderLine('anthropic-beta'))->toBe('skills-2025-10-02')
        ->and($request->getUri()->getQuery())->toBe('source=custom');
});

test('delete and cancel requests are built as before, a body without parameters an empty object', function () {
    $delete = payloadRequest(Payload::delete('files', 'file_011CNha8iCJcU1wXNR6q4V8w'));
    $cancel = payloadRequest(Payload::cancel('messages/batches', 'msgbatch_04Rka1yCsMLGPnR7kfPdgR8x'));

    expect($delete->getMethod())->toBe('DELETE')
        ->and($delete->getUri()->getQuery())->toBe('')
        ->and((string) $delete->getBody())->toBe('')
        ->and($cancel->getMethod())->toBe('POST')
        ->and((string) $cancel->getUri())->toBe('https://api.anthropic.com/v1/messages/batches/msgbatch_04Rka1yCsMLGPnR7kfPdgR8x/cancel')
        ->and((string) $cancel->getBody())->toBe('{}')
        ->and((string) payloadRequest(Payload::raw('POST', 'user_profiles'))->getBody())->toBe('{}');
});
