<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Contracts\TokenProviderContract;
use Anthropic\ValueObjects\AccessToken;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * A `user_oauth` profile with a `client_id` (an interactive login): the access token from the profile's credentials
 * file while it has two minutes left, else a new one from `POST /v1/oauth/token` with the refresh token, both written
 * back to the file (a temporary file, mode 0600, synced and renamed into place). A file that can't be written is never
 * refreshed: the exchange spends the refresh token it holds, and the one that replaces it would be lost. The file is read
 * again on every call, so a token another process refreshed is used, and the token the API just refused is never served
 * again.
 *
 * @internal
 */
class RefreshToken implements TokenProviderContract
{
    private const BETA = 'oauth-2025-04-20';

    private const REFRESH_SECONDS = 120;

    /**
     * How much of its life a stored token needs to be served when it can't be refreshed.
     */
    private const LAST_SECONDS = 30;

    private const RENAME_ATTEMPTS = 5;

    private SensitiveParameterValue $refreshToken;

    /**
     * The token last given, which a second call right after (the API refused it) must not give again.
     */
    private ?SensitiveParameterValue $lastIssued = null;

    /**
     * The refresh token the file held when last read or written: the file's is taken up only when it differs, since a
     * failed write leaves spent ones there.
     */
    private SensitiveParameterValue $inFile;

    private readonly TokenEndpoint $endpoint;

    public function __construct(
        private readonly string $clientId,
        #[SensitiveParameter] string $refreshToken,
        private readonly string $credentialsFile,
        #[SensitiveParameter] string $baseUrl = 'https://api.anthropic.com',
        ?ClientInterface $httpClient = null,
    ) {
        $this->refreshToken = new SensitiveParameterValue($refreshToken);
        $this->inFile = new SensitiveParameterValue($refreshToken);
        $this->endpoint = new TokenEndpoint($baseUrl, $httpClient);
    }

    public function fetchToken(): AccessToken
    {
        $token = $this->stored(ProfileFile::secret($this->credentialsFile));

        if ($token === null) {
            // another process running this client may be refreshing: one at a time, and its token is taken
            $lock = @fopen($this->credentialsFile.'.lock', 'c');

            try {
                if ($lock !== false) {
                    flock($lock, LOCK_EX);
                }

                $stored = ProfileFile::secret($this->credentialsFile);
                $token = $this->stored($stored) ?? ($this->writable() ? $this->refresh($stored) : $this->unwritable($stored));
            } finally {
                if ($lock !== false) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }

        $this->lastIssued = new SensitiveParameterValue($token->token());

        return $token;
    }

    /**
     * The stored access token while it has that long left (two minutes) and isn't the one just refused; the stored refresh
     * token taken up when another process wrote it (it differs from the one the file held before).
     *
     * @param  array<array-key, mixed>  $stored
     */
    private function stored(#[SensitiveParameter] array $stored, int $least = self::REFRESH_SECONDS): ?AccessToken
    {
        if (is_string($stored['refresh_token'] ?? null) && $stored['refresh_token'] !== '' && $stored['refresh_token'] !== $this->inFile->getValue()) {
            $this->refreshToken = new SensitiveParameterValue($stored['refresh_token']);
            $this->inFile = $this->refreshToken;
        }

        $accessToken = $stored['access_token'] ?? null;

        if (! is_string($accessToken) || $accessToken === '' || $accessToken === $this->lastIssued?->getValue()) {
            return null;
        }

        $token = new AccessToken($accessToken, Profiles::expiresAt($stored));

        return $token->isExpired($least) ? null : $token;
    }

    /**
     * Whether `persist()` will be able to keep what an exchange gives: by writing over the file, or by putting another in
     * its place. A file that takes no write can still be replaced through its directory, unless it's mounted on its own, so
     * there its contents are put back as they are to find out.
     */
    private function writable(): bool
    {
        if (is_writable($this->credentialsFile)) {
            return true;
        }

        if (! is_writable(dirname($this->credentialsFile))) {
            return false;
        }

        if (! is_file($this->credentialsFile)) {
            return true;
        }

        set_error_handler(static fn (): bool => true);

        try {
            $contents = file_get_contents($this->credentialsFile);

            return is_string($contents) && $this->replace($contents);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The stored token until its last 30 seconds, where it can't be refreshed.
     *
     * @param  array<array-key, mixed>  $stored
     */
    private function unwritable(#[SensitiveParameter] array $stored): AccessToken
    {
        return $this->stored($stored, self::LAST_SECONDS)
            ?? throw new RuntimeException("The login in {$this->credentialsFile} needs a new access token, and the file can't be written or replaced: a refresh would lose the login. Let this process write there, or keep the file fresh from one that can.");
    }

    /**
     * @param  array<array-key, mixed>  $stored
     */
    private function refresh(#[SensitiveParameter] array $stored): AccessToken
    {
        /** @var string $refreshToken */
        $refreshToken = $this->refreshToken->getValue();

        [$token, $data] = $this->endpoint->exchange([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->clientId,
        ], self::BETA, 'Refresh token exchange');

        if (is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '') {
            $this->refreshToken = new SensitiveParameterValue($data['refresh_token']);
        }

        $this->persist($stored, $token);

        return $token;
    }

    /**
     * The new tokens in the credentials file, beside what else it held: a temporary file put in its place, else the
     * file written over (under the lock this process holds) rather than lose the rotated refresh token. A failure to
     * write at all leaves the old file, whose spent refresh token `stored()` then passes over.
     *
     * @param  array<array-key, mixed>  $stored
     */
    private function persist(#[SensitiveParameter] array $stored, AccessToken $token): void
    {
        unset($stored['expires_at']);
        $credentials = [...$stored, 'version' => '1.0', 'type' => 'oauth_token', 'access_token' => $token->token(), 'refresh_token' => $this->refreshToken->getValue()];

        if ($token->expiresAt !== null) {
            $credentials['expires_at'] = $token->expiresAt;
        }

        $json = json_encode($credentials, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            return;
        }

        // a failed write warns with the paths, and an error handler sees it even under @: none of it reaches the caller's
        set_error_handler(static fn (): bool => true);

        try {
            $saved = $this->replace($json) || file_put_contents($this->credentialsFile, $json) === strlen($json);
        } finally {
            restore_error_handler();
        }

        if ($saved) {
            $this->inFile = $this->refreshToken;
        }
    }

    /**
     * Whether a temporary file holding the JSON (mode 0600, synced) replaced the credentials file. Windows refuses the
     * rename while another process reads the file, so it's tried a few times.
     */
    private function replace(#[SensitiveParameter] string $json): bool
    {
        $temporary = dirname($this->credentialsFile).DIRECTORY_SEPARATOR.'.cred-'.bin2hex(random_bytes(8));
        $handle = fopen($temporary, 'x');

        if ($handle === false) {
            return false;
        }

        chmod($temporary, 0600);

        try {
            $written = fwrite($handle, $json) === strlen($json) && fsync($handle);
        } finally {
            fclose($handle);
        }

        $renamed = false;

        for ($attempt = 0; $written && ! $renamed && $attempt < self::RENAME_ATTEMPTS; $attempt++) {
            if ($attempt > 0) {
                usleep(20_000);
            }

            $renamed = rename($temporary, $this->credentialsFile);
        }

        if (! $renamed) {
            unlink($temporary);
        }

        return $renamed;
    }
}
