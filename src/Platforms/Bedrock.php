<?php

declare(strict_types=1);

namespace Anthropic\Platforms;

use Anthropic\Environment;
use Anthropic\Exceptions\InvalidArgumentException;
use Closure;
use Http\Discovery\Psr17Factory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use stdClass;

/**
 * Claude on Amazon Bedrock through `InvokeModel` (the `bedrock-runtime` endpoint, which takes inference profile IDs such
 * as `global.anthropic.claude-opus-5-6`): `https://bedrock-runtime.{region}.amazonaws.com`, or a base URL of your own,
 * with a Bedrock bearer token (`Authorization: Bearer`) or, without one, AWS credentials signing each request (SigV4,
 * service `bedrock`, through the suggested `aws/aws-sdk-php`). Only Messages and token counting go: the model moves
 * into the path (`model/{model}/invoke`, `invoke-with-response-stream`, `count-tokens`), `anthropic_version` and
 * `anthropic_beta` into the body, and a stream's AWS event stream frames become the Messages API's events. Bedrock
 * doesn't thread messages, so a threaded request gets the API's `thread_unsupported_request` without being sent.
 */
class Bedrock extends Platform
{
    /**
     * The body's version for Bedrock, when no other API version is set (the Bedrock examples' own).
     */
    public const VERSION = 'bedrock-2023-05-31';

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
        // AWS's own configuration (AWS_REGION, then the config file's region for the signing profile, or the active
        // one) when the SDK is installed, else the official SDK's default region
        $region = self::filled($region) ? trim($region) : (AwsSigner::configuredRegion($awsProfile) ?? 'us-east-1');
        $this->baseUri = self::filled($baseUrl)
            ? self::absoluteUrl(self::root($baseUrl, 'Claude on Amazon Bedrock'))
            : 'https://bedrock-runtime.'.self::hostPart($region, 'Claude on Amazon Bedrock', 'region').'.amazonaws.com';
        $this->signer = self::filled($apiKey) ? null : AwsSigner::make('Claude on Amazon Bedrock', 'bedrock', $region, $awsAccessKey, $awsSecretAccessKey, $awsSessionToken, $awsProfile);
    }

    /**
     * Reads AWS_BEARER_TOKEN_BEDROCK, ANTHROPIC_BEDROCK_BASE_URL and AWS_REGION (then AWS_DEFAULT_REGION, then the
     * region in AWS's config file, then `us-east-1`), each unless given; without a token, the AWS SDK's default chain
     * signs.
     */
    public static function fromEnvironment(#[SensitiveParameter] ?string $region = null, #[SensitiveParameter] ?string $baseUrl = null): self
    {
        return new self(
            apiKey: Environment::get('AWS_BEARER_TOKEN_BEDROCK'),
            region: self::given($region, 'AWS_REGION', 'AWS_DEFAULT_REGION'),
            baseUrl: self::given($baseUrl, 'ANTHROPIC_BEDROCK_BASE_URL'),
        );
    }

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    public function headers(): array
    {
        return $this->signer === null ? ['Authorization' => 'Bearer '.trim((string) $this->apiKey)] : [];
    }

    public function middleware(): Closure
    {
        $baseUri = $this->baseUri;
        $basePath = (string) parse_url($baseUri, PHP_URL_PATH);
        $signer = $this->signer;

        return function (RequestInterface $request, Closure $next) use ($baseUri, $basePath, $signer): ResponseInterface {
            $route = self::route($request, $baseUri);
            $countTokens = $route === 'messages/count_tokens';

            if ($route !== null && $route !== 'messages' && ! $countTokens) {
                throw new InvalidArgumentException("Claude on Amazon Bedrock serves Messages and token counting only, so {$route} can't go: use a client of the Claude API for it.");
            }

            if ($route !== null) {
                $body = self::jsonBody($request);

                if (isset($body->thread)) {
                    return self::threadsUnsupported('Claude on Amazon Bedrock');
                }

                // a `thread: null` is no thread, and the platform takes no key it doesn't know
                unset($body->thread);

                $request = self::invokeModel($request, $body, $basePath, $countTokens);
            }

            $request = $request->withoutHeader('x-api-key');

            /** @var Closure(RequestInterface): ResponseInterface $next */
            $response = $next($signer === null ? $request : $signer->sign($request->withoutHeader('Authorization')));

            return $route === null ? $response : self::response($response, $countTokens);
        };
    }

    /**
     * A Messages request as `InvokeModel` takes it.
     */
    private static function invokeModel(RequestInterface $request, stdClass $body, string $basePath, bool $countTokens): RequestInterface
    {
        $model = self::modelSegment($body->model ?? null, 'Claude on Amazon Bedrock');
        unset($body->model);
        $body->anthropic_version ??= self::bodyVersion($request, self::VERSION);
        $betas = array_values(array_filter(array_map(trim(...), explode(',', $request->getHeaderLine('anthropic-beta'))), fn (string $beta): bool => $beta !== ''));

        if ($betas !== [] && ! property_exists($body, 'anthropic_beta')) {
            $body->anthropic_beta = $betas;
        }

        $profile = trim($request->getHeaderLine('anthropic-user-profile-id'));

        // Bedrock reads the user profile here only, and answers without a word when it's missing; a token count takes none
        if ($profile !== '' && ! $countTokens) {
            $body->user_profile_id ??= $profile;
        }

        if ($countTokens) {
            // token counting takes the Messages body wrapped, base64 encoded, with the max_tokens InvokeModel requires,
            // above the thinking budget: the request's own when it is
            $thinking = $body->thinking ?? null;
            $budget = $thinking instanceof stdClass ? $thinking->budget_tokens ?? null : null;
            $budget = is_int($budget) ? $budget : 0;
            $maxTokens = $body->max_tokens ?? null;
            $body->max_tokens = is_int($maxTokens) && $maxTokens > $budget ? $maxTokens : max(1024, $budget + 1);
            $body = (object) ['input' => ['invokeModel' => ['body' => base64_encode(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION))]]];
            $path = "{$basePath}/model/{$model}/count-tokens";
        } else {
            $stream = (bool) ($body->stream ?? false);
            unset($body->stream);
            $path = "{$basePath}/model/{$model}/".($stream ? 'invoke-with-response-stream' : 'invoke');
        }

        $request = $request
            ->withUri(self::withoutBetaQuery($request->getUri()->withPath($path)))
            ->withoutHeader('anthropic-version')
            ->withoutHeader('anthropic-beta')
            ->withoutHeader('anthropic-user-profile-id')
            ->withoutHeader('anthropic-workspace-id')
            ->withHeader('X-Amzn-Bedrock-Accept', 'application/json');

        return self::withJsonBody($request, $body);
    }

    /**
     * The answer as the Messages API gives it: a stream's event stream as server-sent events, a token count's
     * `inputTokens` as `input_tokens`; an error as it came.
     */
    private static function response(ResponseInterface $response, bool $countTokens): ResponseInterface
    {
        if ($response->getStatusCode() >= 300) {
            return $response;
        }

        $type = strtolower($response->getHeaderLine('Content-Type'));

        if (str_contains($type, 'application/vnd.amazon.eventstream')) {
            return $response
                ->withHeader('Content-Type', 'text/event-stream')
                ->withoutHeader('Content-Length')
                ->withBody(new BedrockStream($response->getBody()));
        }

        if (! $countTokens || ! str_contains($type, 'json')) {
            return $response;
        }

        $decoded = json_decode((string) $response->getBody(), true);

        if (is_array($decoded) && array_key_exists('inputTokens', $decoded)) {
            $decoded = ['input_tokens' => $decoded['inputTokens']] + $decoded;
            unset($decoded['inputTokens']);
        }

        return $response
            ->withoutHeader('Content-Length')
            ->withBody((new Psr17Factory)->createStream(json_encode(is_array($decoded) ? $decoded : (object) [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
    }
}
