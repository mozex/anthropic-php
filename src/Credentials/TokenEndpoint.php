<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\OAuthException;
use Anthropic\ValueObjects\AccessToken;
use Closure;
use Http\Discovery\Psr17Factory;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/**
 * `POST {base}/v1/oauth/token`, as the official SDKs send it: a JSON body, the beta header, through a PSR-18 client of
 * its own (never the client's, whose middleware, logger and tracing would see the assertion and the tokens). A failed
 * exchange is an `OAuthException`, as in the official SDK: a refusal names only the error the body gave, and no answer
 * is status 0, which the client's retries leave alone (an identity token with a `jti` is good for one exchange, and a
 * request that timed out may have spent it). It carries no previous exception, whose request or trace would hold what
 * was sent or answered, and its message never holds what was sent, though an endpoint or a proxy echoes it.
 *
 * @internal
 */
class TokenEndpoint
{
    private const PATH = '/v1/oauth/token';

    private const MAX_ERROR_LENGTH = 256;

    private const ERROR_FIELDS = ['error', 'error_description', 'error_uri'];

    /**
     * What a body sends that no message may hold.
     */
    private const SECRET_FIELDS = ['assertion', 'refresh_token'];

    /**
     * The shortest run of characters taken for a piece of a secret that was echoed cut short.
     */
    private const PIECE_LENGTH = 16;

    public function __construct(
        #[SensitiveParameter] private readonly string $baseUrl = 'https://api.anthropic.com',
        private ?ClientInterface $client = null,
    ) {
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
        $host = parse_url($baseUrl, PHP_URL_HOST);

        // a token or an identity token never goes in the clear, but to a local server in a test
        if ($scheme !== 'https' && ! ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true))) {
            $given = str_contains($baseUrl, '@') ? 'the URL given is left out, since it can hold a password' : "got {$baseUrl}";

            throw new InvalidArgumentException("The token endpoint must use HTTPS ({$given}); HTTP goes to localhost only.");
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
        $json = json_encode($body, JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            // never json_encode()'s own exception, whose trace holds the body
            throw new InvalidArgumentException("{$action} not sent: the identity token, or an ID beside it, isn't UTF-8 text.");
        }

        $factory = new Psr17Factory;
        // a profile's base URL may end in /v1, as the API root does
        $base = rtrim($this->baseUrl, '/');
        $base = str_ends_with($base, '/v1') ? substr($base, 0, -3) : $base;
        $request = $factory->createRequest('POST', $base.self::PATH)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('anthropic-beta', $beta)
            ->withBody($factory->createStream($json));

        try {
            $response = ($this->client ??= Psr18ClientDiscovery::find())->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            // PSR-18 throws only when no answer came back (a refused connection, a timeout, a reset mid-transfer)
            $reason = $exception->getMessage();
            $reason = str_contains($base.$reason, '@') ? 'the reason is left out, since its URL can hold a password' : self::detail($reason, $body);

            throw new OAuthException(0, "{$action} got no answer from the token endpoint".($reason === '' ? '' : ": {$reason}"));
        }

        $status = $response->getStatusCode();
        $text = (string) $response->getBody();

        if ($status < 200 || $status >= 300) {
            $detail = self::detail(self::errorFields($text), $body);
            $message = "{$action} failed with status {$status}".($detail === '' ? '' : ": {$detail}");

            throw new OAuthException($status, $describe === null ? $message : $describe($status, $message));
        }

        $data = json_decode($text, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new OAuthException($status, "Invalid JSON in the {$action} response");
        }

        $token = is_array($data) ? ($data['access_token'] ?? null) : null;

        if (! is_array($data) || ! is_string($token) || $token === '') {
            throw new OAuthException($status, "The {$action} response has no access_token");
        }

        $expiresIn = $data['expires_in'] ?? null;

        return [new AccessToken($token, is_numeric($expiresIn) && (int) $expiresIn > 0 ? time() + (int) $expiresIn : null), $data];
    }

    /**
     * The OAuth error fields of a refusal's body, or the body when it has none.
     */
    private static function errorFields(string $text): string
    {
        $data = json_decode($text, true);
        $fields = is_array($data) ? array_intersect_key($data, array_flip(self::ERROR_FIELDS)) : [];

        return $fields === [] ? $text : (string) json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The text's first characters, what was sent masked in it before the cut: whole, or a piece of it.
     *
     * @param  array<string, string>  $sent
     */
    private static function detail(string $text, #[SensitiveParameter] array $sent): string
    {
        foreach (array_intersect_key($sent, array_flip(self::SECRET_FIELDS)) as $secret) {
            if ($secret === '') {
                continue;
            }

            $text = str_replace($secret, '********', $text);
            // a JWT's parts one by one, its dots left out: a piece can stand beside a path or `...`
            $text = (string) preg_replace_callback(
                '/[\w-]{'.self::PIECE_LENGTH.',}/',
                fn (array $run): string => str_contains($secret, $run[0]) ? '********' : $run[0],
                $text,
            );
        }

        // a character at a time, or a byte at a time when the text isn't UTF-8
        $cut = preg_match('/^.{0,'.self::MAX_ERROR_LENGTH.'}/us', $text, $matches) === 1 ? $matches[0] : substr($text, 0, self::MAX_ERROR_LENGTH);

        return $cut === $text ? $text : "{$cut}...";
    }
}
