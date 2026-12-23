<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Contracts\TokenProviderContract;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\ValueObjects\AccessToken;
use Closure;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Workload identity federation: your identity provider's JWT exchanged at `POST /v1/oauth/token` (the RFC 7523
 * `jwt-bearer` grant) for a short-lived token that acts as an Anthropic service account. The identity token comes
 * from a file (read again on every exchange, so a projected token that rotates on disk is always current), a literal,
 * or a closure. The minted token is scoped to the workspace given, or the rule's only one; a request can't switch it.
 */
class WorkloadIdentity implements TokenProviderContract
{
    private const GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    private const BETA = 'oauth-2025-04-20,oidc-federation-2026-04-01';

    /**
     * @var Closure(): mixed
     */
    private readonly Closure $identityToken;

    private readonly TokenEndpoint $endpoint;

    /**
     * @param  (Closure(): string)|null  $identityTokenProvider  the identity token for each exchange
     */
    public function __construct(
        private readonly string $federationRuleId,
        private readonly string $organizationId,
        private readonly ?string $serviceAccountId = null,
        ?string $identityTokenFile = null,
        #[SensitiveParameter] ?string $identityToken = null,
        ?Closure $identityTokenProvider = null,
        private readonly ?string $workspaceId = null,
        #[SensitiveParameter] string $baseUrl = 'https://api.anthropic.com',
        ?ClientInterface $httpClient = null,
    ) {
        $sources = array_filter([$identityTokenFile, $identityToken, $identityTokenProvider], fn (Closure|string|null $source): bool => is_string($source) ? trim($source) !== '' : $source !== null);

        if (count($sources) !== 1) {
            throw new InvalidArgumentException('Pass workload identity federation one identity token: a file, the token, or a provider.');
        }

        if (trim($federationRuleId) === '' || trim($organizationId) === '') {
            throw new InvalidArgumentException('Pass workload identity federation its federation rule ID and organization ID.');
        }

        $this->identityToken = match (true) {
            $identityTokenProvider !== null => $identityTokenProvider,
            $identityTokenFile !== null && trim($identityTokenFile) !== '' => self::fromFile($identityTokenFile),
            default => self::literal((string) $identityToken),
        };
        $this->endpoint = new TokenEndpoint($baseUrl, $httpClient);
    }

    public function fetchToken(): AccessToken
    {
        $identityToken = ($this->identityToken)();

        // sent, it would only be refused, the federation rule taking the blame
        if (! is_string($identityToken) || trim($identityToken) === '') {
            throw new InvalidArgumentException('The identity token provider gave no token.');
        }

        $body = [
            'grant_type' => self::GRANT_TYPE,
            'assertion' => trim($identityToken),
            'federation_rule_id' => $this->federationRuleId,
            'organization_id' => $this->organizationId,
        ];

        if ($this->serviceAccountId !== null && $this->serviceAccountId !== '') {
            $body['service_account_id'] = $this->serviceAccountId;
        }

        if ($this->workspaceId !== null && $this->workspaceId !== '') {
            $body['workspace_id'] = $this->workspaceId;
        }

        [$token] = $this->endpoint->exchange($body, self::BETA, 'Token exchange', $this->hints(...));

        return $token;
    }

    /**
     * A refused exchange's message with the official SDK's hints for a 401, which most often means a rule that
     * doesn't match the identity token.
     */
    private function hints(int $status, string $message): string
    {
        if ($status !== 401) {
            return $message;
        }

        $hints = ['Ensure your federation rule matches your identity token'];

        if ($this->workspaceId === null || $this->workspaceId === '') {
            $hints[] = 'If your federation rule is scoped to multiple workspaces, set ANTHROPIC_WORKSPACE_ID or the workspace ID';
        }

        $hints[] = 'View your authentication events in the Workload identity page of Claude Console for more details';

        return $message.' '.implode('. ', $hints).'.';
    }

    /**
     * @return Closure(): string
     */
    private static function fromFile(string $path): Closure
    {
        return function () use ($path): string {
            $token = @file_get_contents($path);

            if ($token === false) {
                throw new RuntimeException("Failed to read the identity token from {$path}.");
            }

            if (trim($token) === '') {
                throw new RuntimeException("The identity token file {$path} is empty.");
            }

            return $token;
        };
    }

    /**
     * @return Closure(): string
     */
    private static function literal(#[SensitiveParameter] string $token): Closure
    {
        $held = new SensitiveParameterValue($token);

        return function () use ($held): string {
            /** @var string */
            return $held->getValue();
        };
    }
}
