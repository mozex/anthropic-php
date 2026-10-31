<?php

declare(strict_types=1);

use Anthropic\Client;
use Anthropic\Credentials\Credentials;
use Anthropic\Environment;
use Anthropic\Exceptions\InvalidArgumentException;
use Anthropic\Exceptions\WebhookException;
use Anthropic\Factory;
use Anthropic\Webhooks\Webhook;

class Anthropic
{
    /**
     * Creates a new Anthropic Client with the given API token.
     */
    public static function client(#[SensitiveParameter] string $apiKey): Client
    {
        return self::factory()
            ->withApiKey($apiKey)
            ->make();
    }

    /**
     * Creates a new Anthropic Client from the environment variables the official SDKs read: ANTHROPIC_API_KEY (or,
     * without it, ANTHROPIC_AUTH_TOKEN), else the credentials ANTHROPIC_PROFILE, the workload identity federation
     * variables or the active profile give (`Credentials::fromEnvironment()`), and ANTHROPIC_BASE_URL and
     * ANTHROPIC_CUSTOM_HEADERS.
     */
    public static function fromEnvironment(): Client
    {
        $apiKey = Environment::get('ANTHROPIC_API_KEY');
        $authToken = Environment::get('ANTHROPIC_AUTH_TOKEN');

        $credentials = $apiKey === null && $authToken === null ? Credentials::fromEnvironment() : null;

        if ($apiKey === null && $authToken === null && $credentials === null) {
            throw new InvalidArgumentException('Set ANTHROPIC_API_KEY or ANTHROPIC_AUTH_TOKEN, a profile or the workload identity federation variables to create a client from the environment.');
        }

        $factory = self::factory();

        // One credential, as in the official SDKs: the key when both are set, and a profile or federation only without either.
        if ($apiKey !== null) {
            $factory->withApiKey($apiKey);
        } elseif ($authToken !== null) {
            $factory->withAuthToken($authToken);
        } elseif ($credentials !== null) {
            $factory->withCredentials($credentials);
        }

        $factory->withBaseUrl(Environment::get('ANTHROPIC_BASE_URL') ?? '');

        // One "Name: value" header per line; a line that isn't one is skipped.
        foreach (preg_split('/\r\n|\r|\n/', Environment::get('ANTHROPIC_CUSTOM_HEADERS') ?? '') ?: [] as $line) {
            if (preg_match("/^\s*([!#$%&'*+.^_`|~0-9A-Za-z-]+)\s*:(.*)$/", $line, $matches) === 1) {
                $factory->withHttpHeader($matches[1], trim($matches[2]));
            }
        }

        return $factory->make();
    }

    /**
     * A webhook verifier for the endpoint's `whsec_` signing secret, or without one the
     * ANTHROPIC_WEBHOOK_SIGNING_KEY environment variable, as the official SDKs read it.
     */
    public static function webhook(#[SensitiveParameter] ?string $secret = null): Webhook
    {
        $secret ??= Environment::get('ANTHROPIC_WEBHOOK_SIGNING_KEY');

        if ($secret === null || trim($secret) === '') {
            throw new WebhookException('Pass the webhook signing secret, or set ANTHROPIC_WEBHOOK_SIGNING_KEY, to verify a webhook.');
        }

        return new Webhook($secret);
    }

    /**
     * Creates a new factory instance to configure a custom Anthropic Client
     */
    public static function factory(): Factory
    {
        return new Factory;
    }
}
