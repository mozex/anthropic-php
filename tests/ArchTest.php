<?php

declare(strict_types=1);

arch('it will not use debugging functions')
    ->expect(['dd', 'ddd', 'dump', 'ray', 'die', 'var_dump', 'print_r'])
    ->each->not->toBeUsed();

arch('it uses strict types')
    ->expect('Anthropic')
    ->toUseStrictTypes();

arch('contracts')
    ->expect('Anthropic\Contracts')
    ->toOnlyUse([
        'Anthropic\ValueObjects',
        'Anthropic\Exceptions',
        'Anthropic\Resources',
        'Psr\Http\Message\ResponseInterface',
        'Anthropic\Responses',
    ])
    ->toBeInterfaces();

arch('enums')
    ->expect('Anthropic\Enums')
    ->toBeEnums();

arch('exceptions')
    ->expect('Anthropic\Exceptions')
    ->toOnlyUse([
        'Psr\Http\Client',
        'Psr\Http\Message\ResponseInterface',
        // the fake() of each exception
        'Anthropic\Testing\Exceptions\Concerns',
    ])->toImplement(Throwable::class);

arch('resources')->expect('Anthropic\Resources')->toOnlyUse([
    'Anthropic\Contracts',
    'Anthropic\ValueObjects',
    'Anthropic\Exceptions',
    // the stream downloadStream() hands back
    'Psr\Http\Message\StreamInterface',
    'Anthropic\Responses',
    // thread() and toolRunner()
    'Anthropic\Threads\MessageThread',
    'Anthropic\Tools\StreamingToolRunner',
    'Anthropic\Tools\ToolRunner',
    // Messages alone: what its threads and runners know a client that resumes turns by itself by
    'Anthropic\Resumption\AutoResume',
    'Anthropic\Resumption\AutoResumes',
    // the session tool runner, finish(), and which failures follow() goes on through
    'Anthropic\Tools\Sessions',
    // the {} of a tool's schema in an agent sent back
    'Anthropic\Schema\EmptyObjects',
]);

arch('responses')->expect('Anthropic\Responses')->toOnlyUse([
    'Http\Discovery\Psr17Factory',
    'Anthropic\Enums',
    'Anthropic\Exceptions\ErrorException',
    'Anthropic\Exceptions\StructuredOutputException',
    // a stream that went silent, and batch results cut off
    'Anthropic\Exceptions\TimeoutException',
    'Anthropic\Exceptions\TransporterException',
    'Psr\Http\Client\ClientExceptionInterface',
    // only asked whether it exists
    'GuzzleHttp\Handler\ChunkedBodyStream',
    'Anthropic\Schema\Schema',
    'Anthropic\Schema\EmptyObjects',
    'Anthropic\Contracts',
    'Anthropic\Testing\Responses\Concerns',
    'Psr\Http\Message\ResponseInterface',
    'Psr\Http\Message\StreamInterface',
]);

arch('platforms')->expect('Anthropic\Platforms')->toOnlyUse([
    'Anthropic\Environment',
    'Anthropic\Exceptions\InvalidArgumentException',
    'Http\Discovery\Psr17Factory',
    'Psr\Http\Message',
    // EventStream reads Bedrock's stream as the responses read the API's
    'Anthropic\Responses\Concerns\ReadsReadyBytes',
    // GoogleAuth only: the suggested google/auth
    'Google\Auth',
    // a 401 resent with a fresh Google token, and Guzzle's failures at the token endpoint made this client's (GoogleAuth)
    'Anthropic\Credentials\Unauthorized',
    'Anthropic\Exceptions\ConnectionException',
    'Anthropic\Exceptions\OAuthException',
    'GuzzleHttp\Exception\ConnectException',
    'GuzzleHttp\Exception\RequestException',
    'Psr\Http\Client\NetworkExceptionInterface',
    // AwsSigner only: the suggested aws/aws-sdk-php (class by class, since the whole namespace takes a minute to read), its
    // promise, and the trace headers it leaves unsigned
    'Aws\Configuration\ConfigurationResolver',
    'Aws\Credentials\CredentialProvider',
    'Aws\Credentials\Credentials',
    'Aws\Credentials\CredentialsInterface',
    'Aws\Signature\SignatureV4',
    'GuzzleHttp\Promise\PromiseInterface',
    'OpenTelemetry\API\Globals',
]);

arch('credentials')->expect('Anthropic\Credentials')->toOnlyUse([
    'Anthropic\Contracts\TokenProviderContract',
    'Anthropic\Environment',
    // a provider of the caller's, whose failures the client's retries take up
    'Anthropic\Exceptions\ConnectionException',
    'Anthropic\Exceptions\RetryableException',
    'Anthropic\Exceptions\InvalidArgumentException',
    'Anthropic\Exceptions\OAuthException',
    'Anthropic\Exceptions\UnsafeFileException',
    'Anthropic\ValueObjects\AccessToken',
    'Http\Discovery\Psr17Factory',
    'Http\Discovery\Psr18ClientDiscovery',
    'Psr\Http\Client',
    'Psr\Http\Message',
]);

arch('webhooks')->expect('Anthropic\Webhooks')->toOnlyUse([
    'Anthropic\Exceptions\WebhookException',
]);

arch('schemas')->expect('Anthropic\Schema')->toOnlyUse([
    'Anthropic\Exceptions\InvalidArgumentException',
]);

test('nothing needs mbstring, which the package doesn\'t require', function () {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        expect(preg_match('/\bmb_\w+\(/', (string) file_get_contents((string) $file)))->toBe(0, "{$file} calls an mb_ function");
    }
});

arch('threads')->expect('Anthropic\Threads')->toOnlyUse([
    'Anthropic\Contracts\Resources\MessagesContract',
    'Anthropic\Exceptions\ErrorException',
    'Anthropic\Exceptions\InvalidArgumentException',
    // a call that ran on and failed
    'Anthropic\Exceptions\ToolError',
    'Anthropic\Responses\Messages',
    'Anthropic\Contracts\ToolContract',
    'Anthropic\Schema\EmptyObjects',
    'Anthropic\Responses\Meta\MetaInformation',
    // a turn the client resumes by itself goes on as the thread says
    'Anthropic\Resumption\AutoResume',
    'Anthropic\Resumption\AutoResumes',
    'Anthropic\Resumption\Turn',
]);

arch('tools')->expect('Anthropic\Tools')->toOnlyUse([
    'Anthropic\Contracts\Resources\MessagesContract',
    'Anthropic\Contracts\ToolContract',
    // the session tool runner
    'Anthropic\Contracts\Resources\SessionsContract',
    'Anthropic\Contracts\SessionCallRecordContract',
    'Anthropic\Responses\Sessions\SessionEvent',
    'Anthropic\Exceptions\OAuthException',
    'Anthropic\Exceptions\RetryableException',
    'Anthropic\Exceptions\TransporterException',
    'Anthropic\Exceptions\UnserializableResponse',
    'Anthropic\Responses\Messages\CreateResponse',
    'Anthropic\Responses\Messages\CreateStreamedResponse',
    'Anthropic\Responses\Messages\StreamResponse',
    'Anthropic\Threads\MessageThread',
    // the calls that run on: a runner without a thread keeps them itself, and a tool's output is made the same way later
    'Anthropic\Threads\RunningCalls',
    'Anthropic\Threads\ToolOutput',
    'Anthropic\Exceptions\InvalidArgumentException',
    'Anthropic\Exceptions\ToolError',
    'Anthropic\Exceptions\ToolsetException',
    'Anthropic\Exceptions\UnsupportedMcpValueException',
    'Anthropic\ValueObjects\Upload',
    'Anthropic\Responses\Messages\CreateResponseContent',
    'Anthropic\Schema',
    // the runner's spans
    'Anthropic\Exceptions\ConnectionException',
    'Anthropic\Exceptions\ErrorException',
    'Anthropic\Exceptions\TimeoutException',
    'Anthropic\Middleware\OpenTelemetryMiddleware',
    'OpenTelemetry\API',
    'OpenTelemetry\Context',
]);

arch('value objects')->expect('Anthropic\ValueObjects')->toOnlyUse([
    'Http\Discovery\Psr17Factory',
    'Http\Message\MultipartStream\MultipartStreamBuilder',
    'Psr\Http\Message\RequestInterface',
    'Psr\Http\Message\StreamInterface',
    // a download's stream, which throws what download() throws for one cut off
    'Psr\Http\Message\ResponseInterface',
    'Psr\Http\Client\ClientExceptionInterface',
    'Anthropic\Exceptions\TransporterException',
    'Anthropic\Exceptions\TimeoutException',
    'Anthropic\Enums',
    'Anthropic\Contracts',
    'Anthropic\Exceptions\InvalidArgumentException',
    'Anthropic\Responses\Meta\MetaInformation',
]);

arch('middleware')->expect('Anthropic\Middleware')->toOnlyUse([
    'Anthropic\Exceptions\ConnectionException',
    // a response's request ID
    'Anthropic\Exceptions\ErrorException',
    'Anthropic\Exceptions\RetryableException',
    'Anthropic\Exceptions\InvalidArgumentException',
    'Anthropic\Exceptions\TimeoutException',
    'OpenTelemetry\API',
    'OpenTelemetry\Context',
    'Psr\Http\Message\MessageInterface',
    'Http\Discovery\Psr17Factory',
    'Psr\Http\Message\RequestInterface',
    'Psr\Http\Message\ResponseInterface',
    'Psr\Http\Message\StreamInterface',
    // a spliced stream reads the API's as the responses do
    'Anthropic\Responses\Concerns\ReadsReadyBytes',
    // a request's JSON, as the client itself encodes it
    'Anthropic\ValueObjects\Transporter\Payload',
]);

arch('resumption')->expect('Anthropic\Resumption')->toOnlyUse([
    'Anthropic\Exceptions\InvalidArgumentException',
    // a response's request ID
    'Anthropic\Exceptions\ErrorException',
    // the stream both it and the refusal fallback build on
    'Anthropic\Middleware\SplicedStream',
    // what the caller's check gets
    'Anthropic\Responses\Messages\CreateResponse',
    'Anthropic\Responses\Messages\CreateResponseIncompleteContent',
    'Anthropic\Responses\Meta\MetaInformation',
    'Anthropic\Schema\EmptyObjects',
    // a thread's fields, as the client itself encodes them
    'Anthropic\ValueObjects\Transporter\Payload',
    'Http\Discovery\Psr17Factory',
    'Psr\Http\Message\RequestInterface',
    'Psr\Http\Message\ResponseInterface',
]);

arch('client')->expect('Anthropic\Client')->toOnlyUse([
    'Anthropic\Resources',
    'Anthropic\Contracts',
    'Anthropic\Responses\Raw\RawResponse',
    'Anthropic\ValueObjects\ClientSettings',
]);

arch('anthropic')->expect('Anthropic')->toOnlyUse([
    'GuzzleHttp\Client',
    'GuzzleHttp\Exception\BadResponseException',
    // only asked whether it exists, as it does from Guzzle 8 on
    'GuzzleHttp\Exception\NetworkException',
    // and this one from 8.3 on
    'GuzzleHttp\Handler\ChunkedBodyStream',
    'GuzzleHttp\Exception\RequestException',
    'Http\Discovery\Psr17Factory',
    'Http\Discovery\Psr18ClientDiscovery',
    'Http\Message\MultipartStream\MultipartStreamBuilder',
    'Anthropic\Contracts',
    'Anthropic\Resources',
    'Psr\Http\Client',
    'Psr\Http\Message\RequestInterface',
    'Psr\Http\Message\ResponseInterface',
    'Psr\Http\Message\StreamInterface',
    'Psr\Http\Message\UriInterface',
    'Psr\Log\LoggerInterface',
    // withTracing()'s parameter type, which loads nothing
    'OpenTelemetry\API\Trace\TracerInterface',
])->ignoring(['Anthropic\Testing', 'Anthropic\Middleware\OpenTelemetryMiddleware', 'Anthropic\Tools\ToolRunnerSpans', 'Anthropic\Platforms\GoogleAuth', 'Anthropic\Platforms\AwsSigner']);

// google/auth is only suggested: GoogleAuth is the one class that names it, loaded only when no token provider is given.
arch('google auth')->expect('Google\Auth')->toOnlyBeUsedIn(['Anthropic\Platforms\GoogleAuth']);

// aws/aws-sdk-php is only suggested: AwsSigner is the one class that names it, built only when a request is signed. The
// source is searched, since an arch rule on the namespace reads the whole SDK, which takes a minute.
test('aws sdk', function () {
    $source = realpath(__DIR__.'/../src');
    $named = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (preg_match('/(?<![\w\\\\])\\\\?Aws\\\\[A-Z]/', (string) file_get_contents($file->getPathname())) === 1) {
            $named[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1));
        }
    }

    expect($named)->toBe(['Platforms/AwsSigner.php']);
});

// open-telemetry/api is only suggested: a class anywhere else that used it would break every app without it. The tool
// runner names its tracer interface in withTracing()'s signature only, which loads nothing.
arch('open telemetry')->expect(['OpenTelemetry\API', 'OpenTelemetry\Context'])->toOnlyBeUsedIn([
    'Anthropic\Middleware\OpenTelemetryMiddleware',
    'Anthropic\Tools\ToolRunnerSpans',
    // the propagator's fields, behind class_exists(), so a signature leaves the trace headers out
    'Anthropic\Platforms\AwsSigner',
])->ignoring('OpenTelemetry\API\Trace\TracerInterface');

arch('the tracer interface')->expect('OpenTelemetry\API\Trace\TracerInterface')->toOnlyBeUsedIn([
    'Anthropic\Middleware\OpenTelemetryMiddleware',
    'Anthropic\Tools\ToolRunnerSpans',
    'Anthropic\Tools\BaseToolRunner',
]);

test('every test file ends in Test.php', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS));
    $skipped = [];

    foreach ($files as $file) {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(__DIR__) + 1));

        // Pest loads these itself.
        if ($path === 'Pest.php' || str_starts_with($path, 'Helpers/')) {
            continue;
        }

        if ($file->getExtension() === 'php' && ! str_ends_with($path, 'Test.php')) {
            $skipped[] = $path;
        }
    }

    expect($skipped)->toBe([]);
});
