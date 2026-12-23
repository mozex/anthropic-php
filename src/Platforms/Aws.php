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
 * Claude Platform on AWS: `https://aws-external-anthropic.{region}.api.aws/v1`, or a base URL of your own, with an API
 * key from the AWS console (`Authorization: Bearer`) or, without one, AWS credentials signing each request (SigV4,
 * service `aws-external-anthropic`, through the suggested `aws/aws-sdk-php`: the given keys, a profile, or the SDK's
 * default chain), and the workspace every request names (`anthropic-workspace-id`; a request's own, from
 * `withOptions()`, wins). Responses carry AWS's `x-amzn-requestid` beside Anthropic's `request-id`. The gateway serves
 * no user profile action URLs, so a request for one is refused before it's sent: `createEnrollmentUrl()` gives the link.
 */
class Aws extends Platform
{
    private readonly string $baseUri;

    private readonly ?AwsSigner $signer;

    public function __construct(
        #[SensitiveParameter] private readonly ?string $apiKey = null,
        private readonly ?string $workspaceId = null,
        #[SensitiveParameter] ?string $region = null,
        #[SensitiveParameter] ?string $baseUrl = null,
        ?string $awsAccessKey = null,
        #[SensitiveParameter] ?string $awsSecretAccessKey = null,
        #[SensitiveParameter] ?string $awsSessionToken = null,
        ?string $awsProfile = null,
    ) {
        if (! self::filled($workspaceId)) {
            throw new InvalidArgumentException('Pass Claude Platform on AWS the workspace ID, or set ANTHROPIC_AWS_WORKSPACE_ID.');
        }

        if (self::filled($baseUrl)) {
            $this->baseUri = self::root($baseUrl, 'Claude Platform on AWS').'/v1';
        } elseif (self::filled($region)) {
            $this->baseUri = 'https://aws-external-anthropic.'.self::hostPart($region, 'Claude Platform on AWS', 'region').'.api.aws/v1';
        } else {
            throw new InvalidArgumentException('Pass Claude Platform on AWS its region or a base URL, or set AWS_REGION.');
        }

        // an API key wins, as in the official SDK; without one, the request is signed
        $this->signer = self::filled($apiKey) ? null : AwsSigner::make('Claude Platform on AWS', 'aws-external-anthropic', $region, $awsAccessKey, $awsSecretAccessKey, $awsSessionToken, $awsProfile);
    }

    /**
     * Reads ANTHROPIC_AWS_API_KEY, ANTHROPIC_AWS_WORKSPACE_ID, ANTHROPIC_AWS_BASE_URL and AWS_REGION (then
     * AWS_DEFAULT_REGION), each unless given; without a key, the AWS SDK's default chain signs.
     */
    public static function fromEnvironment(?string $workspaceId = null, #[SensitiveParameter] ?string $region = null, #[SensitiveParameter] ?string $baseUrl = null): self
    {
        return new self(
            apiKey: Environment::get('ANTHROPIC_AWS_API_KEY'),
            workspaceId: self::given($workspaceId, 'ANTHROPIC_AWS_WORKSPACE_ID'),
            region: self::given($region, 'AWS_REGION', 'AWS_DEFAULT_REGION'),
            baseUrl: self::given($baseUrl, 'ANTHROPIC_AWS_BASE_URL'),
        );
    }

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    /**
     * The key, unless the request is signed, and the workspace; `withOptions(['workspace_id' => ...])` replaces the
     * workspace for one request.
     */
    public function headers(): array
    {
        $credential = $this->signer === null ? ['Authorization' => 'Bearer '.trim((string) $this->apiKey)] : [];

        return [...$credential, 'anthropic-workspace-id' => trim((string) $this->workspaceId)];
    }

    public function middleware(): Closure
    {
        $signer = $this->signer;

        return function (RequestInterface $request, Closure $next) use ($signer): ResponseInterface {
            if (preg_match('#/v1/user_profiles/[^/]+/action_urls$#', $request->getUri()->getPath()) === 1) {
                throw new InvalidArgumentException('Claude Platform on AWS serves no user profile action URLs: `userProfiles()->createEnrollmentUrl()` gives the customer\'s link there.');
            }

            // the key goes as a bearer token, or the signature takes `Authorization`, so a request's own `x-api-key`
            // (or `Authorization`, when signing) can't carry an Anthropic key here
            $request = $request->withoutHeader('x-api-key');

            /** @var Closure(RequestInterface): ResponseInterface $next */
            return $next($signer === null ? $request : $signer->sign($request->withoutHeader('Authorization')));
        };
    }
}
