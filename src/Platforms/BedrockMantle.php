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
 * the answers stream as the Messages API's events. A request's user profile goes in the body's `user_profile_id`, since
 * Bedrock doesn't read the header. Bedrock doesn't thread messages, so a threaded request gets the API's
 * `thread_unsupported_request` without being sent.
 */
class BedrockMantle extends Platform
{
    private readonly string $baseUri;

    private readonly ?AwsSigner $signer;

    public function __construct(
        #[SensitiveParameter] private readonly ?string $apiKey = null,
        #[SensitiveParameter] ?string $region = null,
        #[SensitiveParameter] ?string $baseUrl = null,
        ?string $awsAccessKey = null,
        #[SensitiveParameter] ?string $awsSecretAccessKey = null,
        #[SensitiveParameter] ?string $awsSessionToken = null,
        ?string $awsProfile = null,
    ) {
        if (self::filled($baseUrl)) {
            $this->baseUri = self::root($baseUrl, 'Claude in Amazon Bedrock').'/v1';
        } elseif (self::filled($region)) {
            $this->baseUri = 'https://bedrock-mantle.'.self::hostPart($region, 'Claude in Amazon Bedrock', 'region').'.api.aws/anthropic/v1';
        } else {
            throw new InvalidArgumentException('Pass Claude in Amazon Bedrock its region or a base URL, or set AWS_REGION.');
        }

        $this->signer = self::filled($apiKey) ? null : AwsSigner::make('Claude in Amazon Bedrock', 'bedrock-mantle', $region, $awsAccessKey, $awsSecretAccessKey, $awsSessionToken, $awsProfile);
    }

    /**
     * Reads AWS_BEARER_TOKEN_BEDROCK (then ANTHROPIC_AWS_API_KEY), ANTHROPIC_BEDROCK_MANTLE_BASE_URL and AWS_REGION
     * (then AWS_DEFAULT_REGION), each unless given; without a token, the AWS SDK's default chain signs.
     */
    public static function fromEnvironment(#[SensitiveParameter] ?string $region = null, #[SensitiveParameter] ?string $baseUrl = null): self
    {
        return new self(
            apiKey: Environment::get('AWS_BEARER_TOKEN_BEDROCK') ?? Environment::get('ANTHROPIC_AWS_API_KEY'),
            region: self::given($region, 'AWS_REGION', 'AWS_DEFAULT_REGION'),
            baseUrl: self::given($baseUrl, 'ANTHROPIC_BEDROCK_MANTLE_BASE_URL'),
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
        $baseUri = $this->baseUri;
        $signer = $this->signer;

        return function (RequestInterface $request, Closure $next) use ($baseUri, $signer): ResponseInterface {
            if (in_array(self::route($request, $baseUri), ['messages', 'messages/count_tokens'], true)) {
                $request = self::prepared($request);

                if ($request === null) {
                    return self::threadsUnsupported('Claude in Amazon Bedrock');
                }
            }

            /** @var Closure(RequestInterface): ResponseInterface $next */
            return $next($signer === null
                // the token goes in `x-api-key`, so a request's own `Authorization` can't carry an Anthropic key here
                ? $request->withoutHeader('Authorization')
                : $signer->sign($request->withoutHeader('Authorization')->withoutHeader('x-api-key')));
        };
    }

    /**
     * The request as Bedrock takes it, or null when it's threaded. Its `anthropic-user-profile-id` moves into the body, as
     * the official SDK sends it: Bedrock answers one that only has the header as if it had none, so nothing would say the
     * request wasn't attributed.
     */
    private static function prepared(RequestInterface $request): ?RequestInterface
    {
        $profile = trim($request->getHeaderLine('anthropic-user-profile-id'));
        $contents = $request->getBody();

        // a body with nothing to read or change goes as it is, never decoded: it can hold megabytes of documents
        if ($profile === '' && $contents->isSeekable() && ! str_contains((string) $contents, '"thread"')) {
            $contents->rewind();

            return $request;
        }

        $body = self::jsonBody($request);

        if (isset($body->thread)) {
            return null;
        }

        // a `thread: null` is no thread, and the platform takes no key it doesn't know
        unset($body->thread);

        if ($profile !== '') {
            $body->user_profile_id ??= $profile;
        }

        return self::withJsonBody($request->withoutHeader('anthropic-user-profile-id'), $body);
    }
}
