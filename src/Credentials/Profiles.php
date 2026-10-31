<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Contracts\TokenProviderContract;
use Anthropic\Environment;
use Anthropic\Exceptions\InvalidArgumentException;
use Closure;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use SensitiveParameter;

/**
 * The profiles the SDKs and the `ant` CLI share: `<config_dir>/configs/<name>.json` (the `authentication` block,
 * `organization_id`, `workspace_id`, `base_url`) and `<config_dir>/credentials/<name>.json` (the cached tokens). The
 * config directory is `ANTHROPIC_CONFIG_DIR`, else `%APPDATA%\Anthropic` on Windows, else `~/.config/anthropic`; the
 * profile is the one named, else `ANTHROPIC_PROFILE`, else `active_config`'s, else `default`. The environment fills what
 * a profile leaves out (its organization, workspace, rule, service account and identity token), never what it sets.
 *
 * @internal
 */
class Profiles
{
    /**
     * The environment variable that fills each federation field a profile leaves out.
     */
    private const FILLED = [
        'organization_id' => 'ANTHROPIC_ORGANIZATION_ID',
        'workspace_id' => 'ANTHROPIC_WORKSPACE_ID',
        'federation_rule_id' => 'ANTHROPIC_FEDERATION_RULE_ID',
        'service_account_id' => 'ANTHROPIC_SERVICE_ACCOUNT_ID',
    ];

    /**
     * The profile's credentials, or null when it has no config file or none this client reads.
     */
    public static function resolve(?string $profile = null, ?string $configDirectory = null, ?ClientInterface $httpClient = null): ?Credentials
    {
        $directory = $configDirectory ?? self::configDirectory();
        $profile ??= Environment::get('ANTHROPIC_PROFILE') ?? self::activeProfile($directory);

        if ($profile === '' || str_contains($profile, '/') || str_contains($profile, '\\') || str_contains($profile, '..')) {
            throw new InvalidArgumentException("The profile name {$profile} isn't one: it can't hold a path.");
        }

        $config = self::readJson($directory.DIRECTORY_SEPARATOR.'configs'.DIRECTORY_SEPARATOR."{$profile}.json");
        $authentication = $config['authentication'] ?? null;

        if (! is_array($authentication)) {
            return null;
        }

        $field = fn (string $key): ?string => self::string($key === 'federation_rule_id' || $key === 'service_account_id' ? $authentication[$key] ?? null : $config[$key] ?? null)
            ?? (isset(self::FILLED[$key]) ? Environment::get(self::FILLED[$key]) : null);
        $baseUrl = self::string($config['base_url'] ?? null);
        $endpoint = $baseUrl ?? 'https://api.anthropic.com';
        $credentialsFile = $directory.DIRECTORY_SEPARATOR.'credentials'.DIRECTORY_SEPARATOR."{$profile}.json";
        $type = $authentication['type'] ?? null;

        $provider = match ($type) {
            'oidc_federation' => self::federation($authentication, $field, $endpoint, $httpClient),
            'user_oauth' => self::userOAuth($authentication, $credentialsFile, $endpoint, $httpClient),
            default => null,
        };

        if ($provider === null) {
            return null;
        }

        // A federation token is scoped to its workspace when it's minted, so only another profile names one per request.
        $workspace = $type === 'oidc_federation' ? null : $field('workspace_id');

        return Credentials::token($provider, $workspace === null ? [] : ['anthropic-workspace-id' => $workspace], $baseUrl);
    }

    /**
     * The JSON object in a file, or an empty array when it's missing or isn't one.
     *
     * @return array<array-key, mixed>
     */
    public static function readJson(string $path): array
    {
        // a missing file is the usual case (no profile), so it's looked for rather than read and warned about
        $contents = is_file($path) ? @file_get_contents($path) : false;
        $data = $contents === false ? null : json_decode($contents, true);

        return is_array($data) ? $data : [];
    }

    /**
     * A credentials file's `expires_at`, when it's a positive Unix time.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function expiresAt(array $data): ?int
    {
        $expiresAt = $data['expires_at'] ?? null;

        return is_numeric($expiresAt) && (int) $expiresAt > 0 ? (int) $expiresAt : null;
    }

    /**
     * @param  array<array-key, mixed>  $authentication
     * @param  Closure(string): ?string  $field
     */
    private static function federation(#[SensitiveParameter] array $authentication, Closure $field, string $endpoint, ?ClientInterface $httpClient): ?TokenProviderContract
    {
        $rule = $field('federation_rule_id');
        $organization = $field('organization_id');
        $identity = is_array($authentication['identity_token'] ?? null) ? $authentication['identity_token'] : [];
        $source = $identity['source'] ?? null;

        // without an identity token block the profile takes the environment's; a source it doesn't know is none
        [$file, $token] = match (true) {
            ! array_key_exists('identity_token', $authentication) => [Environment::get('ANTHROPIC_IDENTITY_TOKEN_FILE'), Environment::get('ANTHROPIC_IDENTITY_TOKEN')],
            $source === 'file' => [self::string($identity['path'] ?? null), null],
            $source === 'literal' => [null, self::string($identity['token'] ?? null)],
            $source === 'env' => [null, Environment::get(self::string($identity['env_var'] ?? null) ?? 'ANTHROPIC_IDENTITY_TOKEN')],
            default => [null, null],
        };

        if ($rule === null || $organization === null || ($file === null && $token === null)) {
            return null;
        }

        return new WorkloadIdentity(
            federationRuleId: $rule,
            organizationId: $organization,
            serviceAccountId: $field('service_account_id'),
            identityTokenFile: $file,
            identityToken: $file === null ? $token : null,
            workspaceId: $field('workspace_id'),
            baseUrl: $endpoint,
            httpClient: $httpClient,
        );
    }

    /**
     * @param  array<array-key, mixed>  $authentication
     */
    private static function userOAuth(array $authentication, string $credentialsFile, string $endpoint, ?ClientInterface $httpClient): ?TokenProviderContract
    {
        $stored = self::readJson($credentialsFile);

        if ($stored === []) {
            return null;
        }

        $clientId = self::string($authentication['client_id'] ?? null);

        if ($clientId === null) {
            return new CredentialsFileToken($credentialsFile);
        }

        $refreshToken = self::string($stored['refresh_token'] ?? null);

        return $refreshToken === null ? null : new RefreshToken($clientId, $refreshToken, $credentialsFile, $endpoint, $httpClient);
    }

    private static function configDirectory(): string
    {
        $directory = Environment::get('ANTHROPIC_CONFIG_DIR');

        if ($directory !== null) {
            return $directory;
        }

        if (DIRECTORY_SEPARATOR === '\\' && ($appData = Environment::get('APPDATA')) !== null) {
            return $appData.DIRECTORY_SEPARATOR.'Anthropic';
        }

        $home = Environment::get('HOME');

        if ($home === null) {
            throw new RuntimeException('Unable to find the home directory for the Anthropic profiles: set ANTHROPIC_CONFIG_DIR.');
        }

        return $home.DIRECTORY_SEPARATOR.'.config'.DIRECTORY_SEPARATOR.'anthropic';
    }

    private static function activeProfile(string $directory): string
    {
        $path = $directory.DIRECTORY_SEPARATOR.'active_config';
        $active = is_file($path) ? trim((string) @file_get_contents($path)) : '';

        return $active === '' ? 'default' : $active;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
