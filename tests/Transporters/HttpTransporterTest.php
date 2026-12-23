<?php

declare(strict_types=1);

use Anthropic\Enums\Transporter\ContentType;
use Anthropic\Exceptions\ErrorException;
use Anthropic\Exceptions\RateLimitException;
use Anthropic\Exceptions\TransporterException;
use Anthropic\Exceptions\UnserializableResponse;
use Anthropic\Transporters\HttpTransporter;
use Anthropic\ValueObjects\ApiKey;
use Anthropic\ValueObjects\Transporter\BaseUri;
use Anthropic\ValueObjects\Transporter\Headers;
use Anthropic\ValueObjects\Transporter\Payload;
use Anthropic\ValueObjects\Transporter\QueryParams;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

beforeEach(function () {
    $this->client = Mockery::mock(ClientInterface::class);

    $apiKey = ApiKey::from('foo');

    $this->http = new HttpTransporter(
        $this->client,
        BaseUri::from('api.anthropic.com/v1'),
        Headers::withAuthorization($apiKey)->withContentType(ContentType::JSON),
        QueryParams::create()->withParam('foo', 'bar'),
        fn (RequestInterface $request): ResponseInterface => $this->client->sendAsyncRequest($request, ['stream' => true]),
    );
});

test('request object', function () {
    $payload = Payload::list('models');

    $response = new Response(200, ['Content-Type' => 'application/json; charset=utf-8', ...metaHeaders()], json_encode([
        'qdwq',
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->withArgs(function (Psr7Request $request) {
            expect($request->getMethod())->toBe('GET')
                ->and($request->getUri())
                ->getHost()->toBe('api.anthropic.com')
                ->getScheme()->toBe('https')
                ->getPath()->toBe('/v1/models');

            return true;
        })->andReturn($response);

    $this->http->requestObject($payload);
});

test('request object response', function () {
    $payload = Payload::list('models');

    $response = new Response(200, ['Content-Type' => 'application/json; charset=utf-8', ...metaHeaders()], json_encode([
        [
            'text' => 'Hey!',
            'index' => 0,
            'logprobs' => null,
            'finish_reason' => 'length',
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    $response = $this->http->requestObject($payload);

    expect($response->data())->toBe([
        [
            'text' => 'Hey!',
            'index' => 0,
            'logprobs' => null,
            'finish_reason' => 'length',
        ],
    ]);
});

test('request object server user errors', function () {
    $payload = Payload::list('models');

    $response = new Response(401, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
        'error' => [
            'message' => 'Incorrect API key provided: foo.',
            'type' => 'invalid_request_error',
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('Incorrect API key provided: foo.')
                ->and($e->getErrorMessage())->toBe('Incorrect API key provided: foo.')
                ->and($e->getErrorType())->toBe('invalid_request_error')
                ->and($e->getStatusCode())->toBe(401);
        });
});

test('request object server errors', function () {
    $payload = Payload::create('complete', ['model' => 'claude-2.1']);

    $response = new Response(401, ['Content-Type' => 'application/json'], json_encode([
        'error' => [
            'message' => 'That model is currently overloaded with other requests. You can ...',
            'type' => 'server_error',
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('That model is currently overloaded with other requests. You can ...')
                ->and($e->getErrorMessage())->toBe('That model is currently overloaded with other requests. You can ...')
                ->and($e->getErrorType())->toBe('server_error');
        });
});

test('error type may be null', function () {
    $payload = Payload::list('models');

    $response = new Response(422, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
        'error' => [
            'message' => 'You exceeded your current quota, please check',
            'type' => null,
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('You exceeded your current quota, please check')
                ->and($e->getErrorMessage())->toBe('You exceeded your current quota, please check')
                ->and($e->getErrorType())->toBeNull();
        });
});

test('error message may be an array', function () {
    $payload = Payload::create('complete', ['model' => 'claude-2.1']);

    $response = new Response(404, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
        'error' => [
            'message' => [
                'Invalid schema for function \'get_current_weather\':',
                'In context=(\'properties\', \'location\'), array schema missing items',
            ],
            'type' => 'invalid_request_error',
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('Invalid schema for function \'get_current_weather\':'.PHP_EOL.'In context=(\'properties\', \'location\'), array schema missing items')
                ->and($e->getErrorMessage())->toBe('Invalid schema for function \'get_current_weather\':'.PHP_EOL.'In context=(\'properties\', \'location\'), array schema missing items')
                ->and($e->getErrorType())->toBe('invalid_request_error');
        });
});

test('error message may be empty', function () {
    $payload = Payload::create('complete', ['model' => 'claude-2.1']);

    $response = new Response(404, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
        'error' => [
            'message' => '',
            'type' => 'invalid_request_error',
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('Unknown error')
                ->and($e->getErrorMessage())->toBe('Unknown error')
                ->and($e->getErrorType())->toBe('invalid_request_error');
        });
});

test('request object client errors', function () {
    $payload = Payload::list('models');

    $baseUri = BaseUri::from('api.anthropic.com');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andThrow(new ConnectException('Could not resolve host.', $payload->toRequest($baseUri, $headers, $queryParams)));

    expect(fn () => $this->http->requestObject($payload))->toThrow(function (TransporterException $e) {
        expect($e->getMessage())->toBe('Could not resolve host.')
            ->and($e->getCode())->toBe(0)
            ->and($e->getPrevious())->toBeInstanceOf(ConnectException::class);
    });
});

test('request object client error in response', function () {
    $payload = Payload::list('models');

    $baseUri = BaseUri::from('api.anthropic.com');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andThrow(new ClientException(
            message: 'Could not resolve host.',
            request: $payload->toRequest($baseUri, $headers, $queryParams),
            response: new Response(401, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
                'error' => [
                    'message' => 'Incorrect API key provided: foo.',
                    'type' => 'invalid_request_error',
                ],
            ]))
        ));

    expect(fn () => $this->http->requestObject($payload))->toThrow(function (ErrorException $e) {
        expect($e->getMessage())
            ->toBe('Incorrect API key provided: foo.');
    });
});

test('request object serialization errors', function () {
    $payload = Payload::list('models');

    $response = new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], 'err');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    $this->http->requestObject($payload);
})->throws(UnserializableResponse::class, 'Syntax error', 0);

test('request plain text', function () {
    $payload = Payload::upload('audio/transcriptions', []);

    $response = new Response(200, ['Content-Type' => 'text/plain; charset=utf-8', ...metaHeaders()], 'Hello, how are you?');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    $response = $this->http->requestObject($payload);

    expect($response->data())->toBe('Hello, how are you?');
});

test('request content', function () {
    $payload = Payload::list('models');

    $response = new Response(200, [], json_encode([
        'qdwq',
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->withArgs(function (Psr7Request $request) {
            expect($request->getMethod())->toBe('GET')
                ->and($request->getUri())
                ->getHost()->toBe('api.anthropic.com')
                ->getScheme()->toBe('https')
                ->getPath()->toBe('/v1/models');

            return true;
        })->andReturn($response);

    $this->http->requestContent($payload);
});

test('request content response', function () {
    $payload = Payload::list('models');

    $response = new Response(200, [], 'My response content');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    $response = $this->http->requestContent($payload);

    expect($response)->toBe('My response content');
});

test('request content client errors', function () {
    $payload = Payload::list('models');

    $baseUri = BaseUri::from('api.anthropic.com');
    $headers = Headers::withAuthorization(ApiKey::from('foo'));
    $queryParams = QueryParams::create();

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andThrow(new ConnectException('Could not resolve host.', $payload->toRequest($baseUri, $headers, $queryParams)));

    expect(fn () => $this->http->requestContent($payload))->toThrow(function (TransporterException $e) {
        expect($e->getMessage())->toBe('Could not resolve host.')
            ->and($e->getCode())->toBe(0)
            ->and($e->getPrevious())->toBeInstanceOf(ConnectException::class);
    });
});

test('request content server errors', function () {
    $payload = Payload::list('models');

    $response = new Response(401, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
        'error' => [
            'message' => 'Incorrect API key provided: foo.',
            'type' => 'invalid_request_error',
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestContent($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('Incorrect API key provided: foo.')
                ->and($e->getErrorMessage())->toBe('Incorrect API key provided: foo.')
                ->and($e->getErrorType())->toBe('invalid_request_error');
        });
});

test('request stream', function () {
    $payload = Payload::create('complete', []);

    $response = new Response(200, [], json_encode([
        'qdwq',
    ]));

    $this->client
        ->shouldReceive('sendAsyncRequest')
        ->once()
        ->withArgs(function (Psr7Request $request) {
            expect($request->getMethod())->toBe('POST')
                ->and($request->getUri())
                ->getHost()->toBe('api.anthropic.com')
                ->getScheme()->toBe('https')
                ->getPath()->toBe('/v1/complete');

            return true;
        })->andReturn($response);

    $response = $this->http->requestStream($payload);

    expect($response->getBody()->eof())
        ->toBeFalse();
});

test('request stream server errors', function () {
    $payload = Payload::create('complete', []);

    $response = new Response(401, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
        'error' => [
            'message' => 'Incorrect API key provided: foo.',
            'type' => 'invalid_request_error',
        ],
    ]));

    $this->client
        ->shouldReceive('sendAsyncRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestStream($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('Incorrect API key provided: foo.')
                ->and($e->getErrorMessage())->toBe('Incorrect API key provided: foo.')
                ->and($e->getErrorType())->toBe('invalid_request_error');
        });
});

test('request object rate limit', function () {
    $payload = Payload::list('models');

    $response = new Response(429, ['Content-Type' => 'application/json; charset=utf-8'], json_encode([
        'error' => [
            'message' => 'Rate limit exceeded',
            'type' => 'rate_limit_error',
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (RateLimitException $e) {
            expect($e->getMessage())->toBe('Rate limit exceeded')
                ->and($e->getErrorType())->toBe('rate_limit_error')
                ->and($e->getStatusCode())->toBe(429)
                ->and($e->response->getStatusCode())->toBe(429);
        });
});

test('rate limit exception is catchable as error exception', function () {
    $payload = Payload::list('models');

    $response = new Response(429, ['Content-Type' => 'application/json; charset=utf-8'], '');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(ErrorException::class);
});

test('request content rate limit', function () {
    $payload = Payload::list('models');

    $response = new Response(429, ['Content-Type' => 'application/json; charset=utf-8'], '');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestContent($payload))
        ->toThrow(RateLimitException::class, 'Request rate limit has been exceeded.');
});

test('request stream rate limit', function () {
    $payload = Payload::create('complete', []);

    $response = new Response(429, ['Content-Type' => 'application/json; charset=utf-8'], '');

    $this->client
        ->shouldReceive('sendAsyncRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestStream($payload))
        ->toThrow(RateLimitException::class, 'Request rate limit has been exceeded.');
});

test('add header', function () {
    $payload = Payload::list('models');

    $response = new Response(200, ['Content-Type' => 'application/json; charset=utf-8', ...metaHeaders()], json_encode([
        'data' => 'test',
    ]));

    $this->http->addHeader('X-Custom', 'custom-value');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->withArgs(function (Psr7Request $request) {
            expect($request->getHeaderLine('X-Custom'))->toBe('custom-value');

            return true;
        })->andReturn($response);

    $this->http->requestObject($payload);
});

test('error exception provides response', function () {
    $payload = Payload::list('models');

    $response = new Response(401, ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => 'req-123'], json_encode([
        'error' => [
            'message' => 'Unauthorized',
            'type' => 'authentication_error',
        ],
    ]));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->response)->toBeInstanceOf(ResponseInterface::class)
                ->and($e->response->getStatusCode())->toBe(401)
                ->and($e->response->getHeaderLine('X-Request-Id'))->toBe('req-123');
        });
});

test('error exception accepts string contents', function () {
    $response = new Response(500);

    $e = new ErrorException('Something went wrong', $response);

    expect($e->getMessage())->toBe('Something went wrong')
        ->and($e->getErrorType())->toBeNull()
        ->and($e->getStatusCode())->toBe(500);
});

test('error exception accepts int status code for backwards compatibility', function () {
    $e = new ErrorException(['message' => 'Bad request', 'type' => 'invalid_request_error'], 400);

    expect($e->getMessage())->toBe('Bad request')
        ->and($e->getErrorType())->toBe('invalid_request_error')
        ->and($e->getStatusCode())->toBe(400)
        ->and($e->response)->toBeNull();
});

test('unserializable response provides response', function () {
    $payload = Payload::list('models');

    $response = new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], 'not-json');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (UnserializableResponse $e) {
            expect($e->response)->toBeInstanceOf(ResponseInterface::class)
                ->and($e->response->getStatusCode())->toBe(200);
        });
});

test('rate limit with no json body', function () {
    $payload = Payload::list('models');

    $response = new Response(429, [], '');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (RateLimitException $e) {
            expect($e->getMessage())->toBe('Request rate limit has been exceeded.')
                ->and($e->getStatusCode())->toBe(429);
        });
});

test('a streamed overload is caught by its error type, before or after the stream starts', function () {
    $client = Anthropic::factory()
        ->withApiKey('foo')
        ->withHttpClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([
            new Response(529, ['Content-Type' => 'application/json'], json_encode([
                'type' => 'error',
                'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded'],
            ])),
            new Response(200, ['Content-Type' => 'text/event-stream'], messagesCompletionStreamError()),
        ]))]))
        ->make();

    $parameters = ['model' => 'claude-haiku-4-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Hello']]];

    expect(fn () => $client->messages()->createStreamed($parameters))
        ->toThrow(function (ErrorException $e) {
            expect($e->getErrorType())->toBe('overloaded_error')
                ->and($e->getStatusCode())->toBe(529);
        })
        ->and(fn () => iterator_to_array($client->messages()->createStreamed($parameters)))
        ->toThrow(function (ErrorException $e) {
            expect($e->getErrorType())->toBe('overloaded_error')
                ->and($e->getStatusCode())->toBe(200);
        });
});

test('a plain text server error throws an error exception', function () {
    $payload = Payload::list('models');

    // composed: no docs example
    $response = new Response(503, ['Content-Type' => 'text/plain'], 'upstream connect error or disconnect/reset before headers. reset reason: overflow
');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('upstream connect error or disconnect/reset before headers. reset reason: overflow')
                ->and($e->getErrorType())->toBeNull()
                ->and($e->getStatusCode())->toBe(503);
        });
});

test('an html server error throws an error exception with the page text', function () {
    $payload = Payload::list('models');

    // composed: no docs example
    $response = new Response(502, ['Content-Type' => 'text/html'], '<html>
<head><title>502 Bad Gateway</title></head>
<body>
<center><h1>502 Bad Gateway</h1></center>
</body>
</html>
');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('502 Bad Gateway')
                ->and($e->getErrorType())->toBeNull()
                ->and($e->getStatusCode())->toBe(502)
                ->and($e->response->getStatusCode())->toBe(502);
        });
});

test('a content request throws on an html error page instead of returning it', function () {
    $payload = Payload::list('models');

    // composed: no docs example
    $response = new Response(502, ['Content-Type' => 'text/html'], '<html><head><title>502 Bad Gateway</title></head></html>');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestContent($payload))
        ->toThrow(ErrorException::class, '502 Bad Gateway');
});

test('a json server error without an error object throws an error exception', function () {
    $payload = Payload::list('models');

    // composed: no docs example
    $response = new Response(500, ['Content-Type' => 'application/json'], '{"message":"Internal server error"}');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('Internal server error')
                ->and($e->getStatusCode())->toBe(500);
        });
});

test('a cloud platform\'s own error gives its message and its request ID', function (array $headers, string $body, string $message, string $requestId) {
    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn(new Response(403, ['Content-Type' => 'application/json', ...$headers], $body));

    expect(fn () => $this->http->requestObject(Payload::list('models')))
        ->toThrow(function (ErrorException $e) use ($message, $requestId) {
            expect($e->getMessage())->toBe($message)
                ->and($e->getRequestId())->toBe($requestId)
                ->and($e->context())->toBe(['anthropic_request_id' => $requestId, 'status' => 403]);
        });
})->with([
    // composed: the shapes AWS's and Azure's gateways answer a refused request with
    'AWS' => [['x-amzn-requestid' => '0a1b2c3d-4e5f-6789-abcd-ef0123456789'], '{"Message":"User is not authorized to perform: bedrock:InvokeModel"}', 'User is not authorized to perform: bedrock:InvokeModel', '0a1b2c3d-4e5f-6789-abcd-ef0123456789'],
    'Azure' => [['apim-request-id' => 'f9e8d7c6-b5a4-3210-fedc-ba9876543210'], '{"statusCode":403,"message":"Access denied due to invalid subscription key."}', 'Access denied due to invalid subscription key.', 'f9e8d7c6-b5a4-3210-fedc-ba9876543210'],
]);

test('a body whose top-level message isn\'t text is quoted, as any other without an error', function () {
    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn(new Response(500, ['Content-Type' => 'application/json'], '{"message":{"code":1}}'));

    expect(fn () => $this->http->requestObject(Payload::list('models')))->toThrow(ErrorException::class, '{"message":{"code":1}}');
});

test('an error body that is not valid json throws an error exception', function () {
    $payload = Payload::list('models');

    $response = new Response(500, ['Content-Type' => 'application/json'], 'not-json');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('not-json')
                ->and($e->getStatusCode())->toBe(500);
        });
});

test('an empty error body falls back to the reason phrase', function () {
    $payload = Payload::list('models');

    $response = new Response(503, [], '');

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('Service Unavailable')
                ->and($e->getStatusCode())->toBe(503);
        });
});

test('a long error line is cut to 200 characters', function () {
    $payload = Payload::list('models');

    $response = new Response(502, ['Content-Type' => 'text/plain'], str_repeat('é', 300));

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe(str_repeat('é', 200));
        });
});

test('an error line with multibyte characters stays valid utf-8', function () {
    $payload = Payload::list('models');

    // composed: no docs example
    $response = new Response(502, ['Content-Type' => 'text/plain'], "Ошибка сервера: х\n入口エラー");

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) {
            expect($e->getMessage())->toBe('Ошибка сервера: х');
        });
});

test('an error value that is not an object still throws an error exception', function (int $status, string $body, string $exception, string $message) {
    $payload = Payload::list('models');

    // composed: no docs example
    $response = new Response($status, ['Content-Type' => 'application/json'], $body);

    $this->client
        ->shouldReceive('sendRequest')
        ->once()
        ->andReturn($response);

    expect(fn () => $this->http->requestObject($payload))
        ->toThrow(function (ErrorException $e) use ($exception, $message) {
            expect($e)->toBeInstanceOf($exception)
                ->and($e->getMessage())->toBe($message);
        });
})->with([
    'a number' => [403, '{"error":403,"message":"Gateway failure"}', ErrorException::class, 'Gateway failure'],
    'a boolean' => [500, '{"error":true,"message":"Gateway failure"}', ErrorException::class, 'Gateway failure'],
    'a string' => [500, '{"error":"Gateway failure"}', ErrorException::class, 'Gateway failure'],
    'a string on a 429' => [429, '{"error":"Too many requests"}', RateLimitException::class, 'Too many requests'],
]);
