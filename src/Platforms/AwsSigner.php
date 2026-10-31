<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Exceptions\InvalidArgumentException;
use Aws\Credentials\CredentialProvider;
use Aws\Credentials\Credentials;
use Aws\Credentials\CredentialsInterface;
use Aws\Signature\SignatureV4;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use OpenTelemetry\API\Globals;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Signs a platform's requests with AWS Signature Version 4 through the suggested `aws/aws-sdk-php`: the given keys,
 * a profile (SSO, then the credentials file), or the SDK's default chain (the environment, the config files, the
 * container and instance roles). Every reference to the AWS SDK is here, so a platform with an API key loads without it.
 *
 * @internal
 */
class AwsSigner
{
    /**
     * The trace context headers, which a proxy or a mesh may rewrite, so they're never signed (as the official SDK).
     */
    private const TRACE_HEADERS = ['traceparent', 'tracestate', 'baggage'];

    /**
     * @param  Closure(): mixed  $credentials  the AWS SDK's credential provider, giving a promise of credentials
     */
    private function __construct(
        private readonly SignatureV4 $signer,
        private readonly Closure $credentials,
    ) {}

    /**
     * A signer for the service in the region, refusing what can't sign: no AWS SDK, no region, half a key pair.
     */
    public static function make(
        string $platform,
        string $service,
        ?string $region,
        ?string $accessKeyId = null,
        #[SensitiveParameter] ?string $secretAccessKey = null,
        #[SensitiveParameter] ?string $sessionToken = null,
        ?string $profile = null,
    ): self {
        // what can be checked without the SDK comes first, so a configuration mistake is named before a missing package
        if (! self::filled($region)) {
            throw new InvalidArgumentException("Pass {$platform} its region to sign with AWS credentials, or set AWS_REGION.");
        }

        $hasKey = self::filled($accessKeyId);
        $hasSecret = self::filled($secretAccessKey);

        if ($hasKey !== $hasSecret) {
            throw new InvalidArgumentException("Pass {$platform} both an AWS access key ID and its secret access key.");
        }

        if (! class_exists(SignatureV4::class)) {
            throw new RuntimeException("{$platform} needs the aws/aws-sdk-php package to sign with AWS credentials: run `composer require aws/aws-sdk-php`, or pass an API key.");
        }

        $credentials = match (true) {
            $hasKey => CredentialProvider::fromCredentials(new Credentials(trim((string) $accessKeyId), trim((string) $secretAccessKey), self::filled($sessionToken) ? trim($sessionToken) : null)),
            self::filled($profile) => CredentialProvider::memoize(CredentialProvider::chain(CredentialProvider::sso(trim($profile)), CredentialProvider::ini(trim($profile)))),
            default => CredentialProvider::defaultProvider(),
        };

        return new self(new SignatureV4($service, trim($region)), $credentials(...));
    }

    /**
     * The request signed as it will be sent, its trace context left out of the signature and put back after.
     */
    public function sign(RequestInterface $request): RequestInterface
    {
        $promise = ($this->credentials)();
        $credentials = $promise instanceof PromiseInterface ? $promise->wait() : $promise;

        if (! $credentials instanceof CredentialsInterface) {
            throw new RuntimeException('The AWS credential provider gave no credentials.');
        }

        $held = [];

        foreach ([...self::TRACE_HEADERS, ...self::propagatorFields()] as $name) {
            $name = strtolower($name);

            if (! isset($held[$name]) && $request->hasHeader($name)) {
                $held[$name] = $request->getHeader($name);
                $request = $request->withoutHeader($name);
            }
        }

        $request = $this->signer->signRequest($request, $credentials);

        foreach ($held as $name => $values) {
            $request = $request->withHeader($name, $values);
        }

        return $request;
    }

    /**
     * The headers the registered OpenTelemetry propagator writes, when the suggested package is installed.
     *
     * @return list<string>
     */
    private static function propagatorFields(): array
    {
        if (! class_exists(Globals::class)) {
            return [];
        }

        try {
            return array_values(array_filter(Globals::propagator()->fields(), is_string(...)));
        } catch (Throwable) {
            // a propagator that fails must not fail the request
            return [];
        }
    }

    /**
     * @phpstan-assert-if-true =string $value
     */
    private static function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
