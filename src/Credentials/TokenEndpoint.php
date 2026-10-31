<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\OAuthException;
use Anthropic\ValueObjects\AccessToken;
use Closure;
use Http\Discovery\Psr17Factory;
use Http\Discovery\Psr18ClientDiscovery;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/**
 * `POST {base}/v1/oauth/token`, as the official SDKs send it: a JSON body, the beta header, through a PSR-18 client of
 * its own (never the client's, whose middleware, logger and tracing would see the assertion and the tokens). A failed
 * exchange is an `OAuthException`, as in the official SDK: a refusal names only the error the body gave, and no answer
 * is status 0, which the client's retries leave alone (an identity token with a `jti` is good for one exchange, and a
 * request that timed out may have spent it).
 *
 * @internal
 */
class TokenEndpoint
{
    private const PATH = '/v1/oauth/token';

    private const MAX_ERROR_LENGTH = 256;

    private const ERROR_FIELDS = ['error', 'error_description', 'error_uri'];

    public function __construct(
        private readonly string $baseUrl = 'https://api.anthropic.com',
        private ?ClientInterface $client = null,
    ) {
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
        $host = parse_url($baseUrl, PHP_URL_HOST);

        // a token or an identity token never goes in the clear, but to a local server in a test
        if ($scheme !== 'https' && ! ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true))) {
            throw new InvalidArgumentException("The token endpoint must use HTTPS (got {$baseUrl}); HTTP goes to localhost only.");
        }
    }

    /**
     * The token the endpoint gives for the body, with its expiry from `expires_in`, and the whole answer.
     *
     * @param  array<string, string>  $body
     * @param  Closure(int, string): string|null  $describe  the message for a refusal, from its status and the redacted detail
     * @return array{0: AccessToken, 1: array<array-key, mixed>}
     */
    public function exchange(#[SensitiveParameter] array $body, string $beta, string $action, ?Closure $describe = null): array
    {
        $factory = new Psr17Factory;
        // a profile's base URL may end in /v1, as the API root does
        $base = rtrim($this->baseUrl, '/');
        $base = str_ends_with($base, '/v1') ? substr($base, 0, -3) : $base;
        $request = $factory->createRequest('POST', $base.self::PATH)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('anthropic-beta', $beta)
            ->withBody($factory->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));

        try {
            $response = ($this->client ??= Psr18ClientDiscovery::find())->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            // PSR-18 throws only when no answer came back (a refused connection, a timeout, a reset mid-transfer)
            throw new OAuthException(0, "{$action} got no answer from the token endpoint", $exception);
        }

        $status = $response->getStatusCode();
        $text = (string) $response->getBody();

        if ($status < 200 || $status >= 300) {
            $detail = self::redact($text);
            $message = "{$action} failed with status {$status}".($detail === '' ? '' : ": {$detail}");

            throw new OAuthException($status, $describe === null ? $message : $describe($status, $message));
        }

        try {
            $data = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new OAuthException($status, "Invalid JSON in the {$action} response", $exception);
        }

        $token = is_array($data) ? ($data['access_token'] ?? null) : null;

        if (! is_array($data) || ! is_string($token) || $token === '') {
            throw new OAuthException($status, "The {$action} response has no access_token");
        }

        $expiresIn = $data['expires_in'] ?? null;

        return [new AccessToken($token, is_numeric($expiresIn) && (int) $expiresIn > 0 ? time() + (int) $expiresIn : null), $data];
    }

    /**
     * The OAuth error fields of a refusal's body, else its first characters: never the rest, which can echo what was
     * sent.
     */
    private static function redact(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $data = json_decode($text, true);
        $fields = is_array($data) ? array_intersect_key($data, array_flip(self::ERROR_FIELDS)) : [];
        $detail = $fields === [] ? mb_substr($text, 0, self::MAX_ERROR_LENGTH) : (json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '');

        return mb_strlen($detail) > self::MAX_ERROR_LENGTH ? mb_substr($detail, 0, self::MAX_ERROR_LENGTH).'...' : $detail;
    }
}
