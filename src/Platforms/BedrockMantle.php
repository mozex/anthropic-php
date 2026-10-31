<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Environment;
use Anthropic\Exceptions\InvalidArgumentException;
use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

/**
 * Claude in Amazon Bedrock: the Messages API at `https://bedrock-mantle.{region}.api.aws/anthropic/v1`, or a base URL
 * of your own, with a Bedrock bearer token in `x-api-key` (as the page says to pass one; the official SDK sends it as
 * `Authorization: Bearer`) or, without one, AWS credentials signing each request (SigV4, service `bedrock-mantle`,
 * through the suggested `aws/aws-sdk-php`). Model IDs carry the `anthropic.` prefix (`anthropic.claude-opus-5-5`), and
 * the answers stream as the Messages API's events.
 */
class BedrockMantle extends Platform
{
    private readonly string $baseUri;

    private readonly ?AwsSigner $signer;

    public function __construct(
        #[SensitiveParameter] private readonly ?string $apiKey = null,
        ?string $region = null,
        ?string $baseUrl = null,
        ?string $awsAccessKey = null,
        #[SensitiveParameter] ?string $awsSecretAccessKey = null,
        #[SensitiveParameter] ?string $awsSessionToken = null,
        ?string $awsProfile = null,
    ) {
        if (self::filled($baseUrl)) {
            $this->baseUri = rtrim(trim($baseUrl), '/').'/v1';
        } elseif (self::filled($region)) {
            $this->baseUri = 'https://bedrock-mantle.'.trim($region).'.api.aws/anthropic/v1';
        } else {
            throw new InvalidArgumentException('Pass Claude in Amazon Bedrock its region or a base URL, or set AWS_REGION.');
        }

        $this->signer = self::filled($apiKey) ? null : AwsSigner::make('Claude in Amazon Bedrock', 'bedrock-mantle', $region, $awsAccessKey, $awsSecretAccessKey, $awsSessionToken, $awsProfile);
    }

    /**
     * Reads AWS_BEARER_TOKEN_BEDROCK (then ANTHROPIC_AWS_API_KEY), ANTHROPIC_BEDROCK_MANTLE_BASE_URL and AWS_REGION
     * (then AWS_DEFAULT_REGION), each unless given; without a token, the AWS SDK's default chain signs.
     */
    public static function fromEnvironment(?string $region = null, ?string $baseUrl = null): self
    {
        return new self(
            apiKey: Environment::get('AWS_BEARER_TOKEN_BEDROCK') ?? Environment::get('ANTHROPIC_AWS_API_KEY'),
            region: $region ?? Environment::get('AWS_REGION') ?? Environment::get('AWS_DEFAULT_REGION'),
            baseUrl: $baseUrl ?? Environment::get('ANTHROPIC_BEDROCK_MANTLE_BASE_URL'),
        );
    }

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    public function headers(): array
    {
        return $this->signer === null ? ['x-api-key' => trim((string) $this->apiKey)] : [];
    }

    public function middleware(): Closure
    {
        $signer = $this->signer;

        return function (RequestInterface $request, Closure $next) use ($signer): ResponseInterface {
            /** @var Closure(RequestInterface): ResponseInterface $next */
            return $next($signer === null
                // the token goes in `x-api-key`, so a request's own `Authorization` can't carry an Anthropic key here
                ? $request->withoutHeader('Authorization')
                : $signer->sign($request->withoutHeader('Authorization')->withoutHeader('x-api-key')));
        };
    }
}
