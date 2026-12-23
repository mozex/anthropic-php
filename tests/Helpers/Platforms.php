<?php

declare(strict_types=1);

// AWS's signer reads the time through an unqualified gmdate() in its own namespace, so this one, loaded before any
// signing, gives the time awsSignedAt() fixes, and the real time otherwise.

namespace Aws\Signature {
    function gmdate(string $format, ?int $timestamp = null): string
    {
        $fixed = $GLOBALS['anthropicAwsSigningTime'] ?? null;

        return \gmdate($format, $timestamp ?? (is_int($fixed) ? $fixed : \time()));
    }
}

// A Google token's age, by the time() the platforms call unqualified: withPlatformTime() moves it on.

namespace Anthropic\Platforms {
    function time(): int
    {
        $later = $GLOBALS['anthropicPlatformTime'] ?? 0;

        return \time() + (is_int($later) ? $later : 0);
    }
}

namespace {
    use Anthropic\Client;
    use Anthropic\Platforms\Platform;
    use Aws\Credentials\Credentials;
    use Aws\Signature\SignatureV4;
    use GuzzleHttp\Client as GuzzleClient;
    use GuzzleHttp\Handler\MockHandler;
    use GuzzleHttp\HandlerStack;
    use GuzzleHttp\Middleware;
    use GuzzleHttp\Psr7\Request;
    use GuzzleHttp\Psr7\Response;
    use Psr\Http\Message\RequestInterface;
    use Psr\Http\Message\ResponseInterface;

    /**
     * A Guzzle mock that answers in order (an exception thrown as the client would), keeping every request in
     * `$history`.
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    function platformHttp(array &$history, ResponseInterface|Throwable|Closure ...$responses): GuzzleClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new GuzzleClient(['handler' => $stack]);
    }

    /**
     * A client on the platform over `platformHttp()`; a first-party key, token, workspace and base URI are set too, to show
     * the platform replaces them.
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    function platformClient(Platform $platform, array &$history, ResponseInterface ...$responses): Client
    {
        $http = platformHttp($history, ...$responses);

        return Anthropic::factory()
            ->withApiKey('sk-ant-first-party')
            ->withAuthToken('first-party-token')
            ->withWorkspaceId('wrkspc_first_party')
            ->withBaseUri('api.anthropic.com/v1')
            ->withPlatform($platform)
            ->withHttpClient($http)
            ->withStreamHandler(fn (RequestInterface $request): ResponseInterface => $http->sendRequest($request))
            ->withMaxRetries(2)
            ->withRetrySleep(fn (int $milliseconds) => null)
            ->make();
    }

    /**
     * A Messages answer with the platform's headers.
     *
     * @param  array<string, string>  $headers
     */
    function platformAnswer(array $headers = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/json', ...$headers], json_encode(messagesCompletion()));
    }

    /**
     * A user profile list, an organization route's answer.
     */
    function platformProfileList(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], userProfilesDocsExamples()['profile list']);
    }

    /**
     * The Messages call every platform test sends.
     *
     * @return array<string, mixed>
     */
    function platformMessage(string $model = 'claude-opus-5-5'): array
    {
        return ['model' => $model, 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Hello, Claude']]];
    }

    /**
     * Runs the callback with only the given platform variables set (the AWS SDK's among them), then puts the
     * environment back.
     *
     * @param  array<string, string>  $values
     */
    function withPlatformEnvironment(array $values, Closure $callback): mixed
    {
        // ANTHROPIC_CONFIG_DIR isn't cleared: without the suite's own, a test could read a real profile
        $cleared = ['ANTHROPIC_API_KEY', 'ANTHROPIC_AUTH_TOKEN', 'ANTHROPIC_BASE_URL', 'ANTHROPIC_PROFILE', 'ANTHROPIC_FOUNDRY_API_KEY', 'ANTHROPIC_FOUNDRY_RESOURCE', 'ANTHROPIC_FOUNDRY_BASE_URL', 'ANTHROPIC_AWS_API_KEY', 'ANTHROPIC_AWS_WORKSPACE_ID', 'ANTHROPIC_AWS_BASE_URL', 'AWS_REGION', 'AWS_DEFAULT_REGION', 'ANTHROPIC_GOOGLE_CLOUD_PROJECT', 'GOOGLE_CLOUD_PROJECT', 'ANTHROPIC_GOOGLE_CLOUD_WORKSPACE_ID', 'ANTHROPIC_GOOGLE_CLOUD_LOCATION', 'ANTHROPIC_GOOGLE_CLOUD_BASE_URL', 'AWS_BEARER_TOKEN_BEDROCK', 'ANTHROPIC_BEDROCK_BASE_URL', 'ANTHROPIC_BEDROCK_MANTLE_BASE_URL', 'CLOUD_ML_REGION', 'GCLOUD_PROJECT', 'GOOGLE_CLOUD_PROJECT_ID', 'ANTHROPIC_VERTEX_BASE_URL', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN', 'AWS_PROFILE', 'ANTHROPIC_FEDERATION_RULE_ID', 'ANTHROPIC_ORGANIZATION_ID', 'ANTHROPIC_SERVICE_ACCOUNT_ID', 'ANTHROPIC_IDENTITY_TOKEN_FILE', 'ANTHROPIC_IDENTITY_TOKEN', 'ANTHROPIC_WORKSPACE_ID'];
        $saved = [];

        // every name it clears or sets is put back after
        foreach (array_unique([...$cleared, ...array_keys($values)]) as $name) {
            $saved[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];

            if (in_array($name, $cleared, true)) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            }
        }

        try {
            // the process too, which the AWS SDK's own providers read
            foreach ($values as $name => $value) {
                $_ENV[$name] = $value;
                putenv("{$name}={$value}");
            }

            return $callback();
        } finally {
            foreach ($saved as $name => [$env, $server, $process]) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);

                if ($env !== null) {
                    $_ENV[$name] = $env;
                }

                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }

                if ($process !== false) {
                    putenv("{$name}={$process}");
                }
            }
        }
    }

    /**
     * Runs the callback with AWS's signer at a fixed time.
     */
    function awsSignedAt(string $time, Closure $callback): mixed
    {
        $GLOBALS['anthropicAwsSigningTime'] = strtotime($time);

        try {
            return $callback();
        } finally {
            unset($GLOBALS['anthropicAwsSigningTime']);
        }
    }

    /**
     * Moves the platforms' clock on by the seconds given, until the callback ends or moves it again.
     */
    function withPlatformTime(Closure $callback): mixed
    {
        try {
            return $callback(function (int $seconds): void {
                $GLOBALS['anthropicPlatformTime'] = ($GLOBALS['anthropicPlatformTime'] ?? 0) + $seconds;
            });
        } finally {
            unset($GLOBALS['anthropicPlatformTime']);
        }
    }

    /**
     * The signed request as AWS would check it: only the headers it names as signed, signed again at the same time with
     * the same credentials, gives the same signature, so the signature covers the request as it was sent.
     */
    function resignedAuthorization(RequestInterface $request, string $service, string $region, ?string $sessionToken = null): string
    {
        preg_match('/SignedHeaders=([^,]+)/', $request->getHeaderLine('Authorization'), $matches);
        $signed = explode(';', $matches[1] ?? '');
        $copy = new Request($request->getMethod(), $request->getUri(), [], (string) $request->getBody());

        foreach ($signed as $name) {
            if (! in_array($name, ['x-amz-date', 'x-amz-security-token'], true)) {
                $copy = $copy->withHeader($name, $request->getHeader($name));
            }
        }

        return (new SignatureV4($service, $region))
            ->signRequest($copy, new Credentials('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', $sessionToken))
            ->getHeaderLine('Authorization');
    }

    /**
     * One AWS event stream message: the prelude and its checksum, the headers by type, the payload and the message's
     * checksum.
     *
     * @param  list<array{name: string, type: int, value: bool|int|string}>  $headers
     */
    function eventStreamFrame(array $headers, string $payload): string
    {
        $encoded = '';

        foreach ($headers as $header) {
            $value = $header['value'];
            $encoded .= chr(strlen($header['name'])).$header['name'].chr($header['type']).match ($header['type']) {
                0, 1 => '',
                2 => pack('c', $value),
                3 => pack('n', (int) $value & 0xFFFF),
                4 => pack('N', (int) $value & 0xFFFFFFFF),
                5, 8 => pack('J', $value),
                6, 7 => pack('n', strlen((string) $value)).$value,
                9 => (string) $value,
            };
        }

        $prelude = pack('NN', 16 + strlen($encoded) + strlen($payload), strlen($encoded));
        $message = $prelude.pack('N', crc32($prelude)).$encoded.$payload;

        return $message.pack('N', crc32($message));
    }

    /**
     * A Bedrock `InvokeModelWithResponseStream` body carrying the server-sent events' data, each in a `chunk` frame as
     * Bedrock sends them (`{"bytes": base64}`), then the frames given after.
     */
    function bedrockEventStream(string $events, string ...$after): string
    {
        $body = '';

        foreach (explode("\n", $events) as $line) {
            if (str_starts_with($line, 'data: ')) {
                $body .= eventStreamFrame([
                    ['name' => ':event-type', 'type' => 7, 'value' => 'chunk'],
                    ['name' => ':content-type', 'type' => 7, 'value' => 'application/json'],
                    ['name' => ':message-type', 'type' => 7, 'value' => 'event'],
                ], json_encode(['bytes' => base64_encode(substr($line, 6))], JSON_THROW_ON_ERROR));
            }
        }

        return $body.implode('', $after);
    }
}
