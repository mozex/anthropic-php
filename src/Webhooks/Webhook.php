<?php

declare(strict_types=1);

namespace Anthropic\Webhooks;

use Anthropic\Exceptions\WebhookException;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Verifies Anthropic's webhook deliveries, which follow the Standard Webhooks specification: each carries the
 * `webhook-id`, `webhook-timestamp` and `webhook-signature` headers, the signature `v1,` and the base64 of an HMAC-SHA256
 * over `{id}.{timestamp}.{body}`, keyed with the endpoint's `whsec_` signing secret. `unwrap()` verifies a delivery and
 * reads its event; `sign()` and `headers()` sign one, for tests.
 */
class Webhook
{
    /**
     * The prefix the Console shows the signing secret with; the rest is the key, base64 encoded.
     */
    private const PREFIX = 'whsec_';

    /**
     * The data fields only some event types have, each a string when present.
     */
    private const OPTIONAL = ['organization_id', 'workspace_id', 'session_thread_id', 'vault_id', 'enforcement_action_id'];

    /**
     * The decoded key, held so a dump or a stack trace never shows it.
     */
    private readonly SensitiveParameterValue $key;

    /**
     * @param  string  $secret  the endpoint's `whsec_` signing secret, the prefix optional
     * @param  int  $tolerance  the seconds a delivery's timestamp may be from now, either way: five minutes, as the SDKs
     */
    public function __construct(#[SensitiveParameter] string $secret, private readonly int $tolerance = 300)
    {
        $secret = trim($secret);

        if (str_starts_with($secret, self::PREFIX)) {
            $secret = substr($secret, strlen(self::PREFIX));
        }

        $key = base64_decode($secret, true);

        if ($key === false || $key === '') {
            throw new WebhookException('A webhook signing secret is the endpoint\'s whsec_ value, base64 after the prefix.');
        }

        if ($tolerance < 0) {
            throw new WebhookException('A webhook tolerance is a number of seconds of at least 0.');
        }

        $this->key = new SensitiveParameterValue($key);
    }

    /**
     * Verifies a delivery, then reads its event. The body is the request's raw body, never one decoded and encoded
     * again, since the signature covers its exact bytes.
     *
     * @param  array<array-key, mixed>  $headers  the request's headers, in any case, each a string or a list of them
     */
    public function unwrap(string $body, array $headers): WebhookEvent
    {
        $this->verify($body, $headers);

        return self::parseUnverified($body);
    }

    /**
     * Throws unless the delivery carries a signature of this body by this secret, timestamped within the tolerance.
     * Every signature in the header is tried (several are sent while a secret is rotated); one of another version or
     * malformed is skipped.
     *
     * @param  array<array-key, mixed>  $headers  the request's headers, in any case, each a string or a list of them
     */
    public function verify(string $body, array $headers): void
    {
        $id = self::header($headers, 'webhook-id');
        $timestamp = self::header($headers, 'webhook-timestamp');
        $signatures = self::header($headers, 'webhook-signature');

        if ($id === null || $timestamp === null || $signatures === null) {
            throw new WebhookException('A webhook delivery carries the webhook-id, webhook-timestamp and webhook-signature headers.');
        }

        // digits only: an integer read loosely would take "1614265330abc"
        if (preg_match('/^[1-9][0-9]{0,18}$/D', $timestamp) !== 1) {
            throw new WebhookException('The webhook-timestamp header is a Unix timestamp in seconds.');
        }

        $age = time() - (int) $timestamp;

        if ($age > $this->tolerance) {
            throw new WebhookException("The webhook delivery is too old: it was signed more than {$this->tolerance} seconds ago.");
        }

        if (-$age > $this->tolerance) {
            throw new WebhookException("The webhook delivery is too new: it was signed more than {$this->tolerance} seconds from now.");
        }

        $expected = $this->sign($id, (int) $timestamp, $body);

        foreach (explode(' ', $signatures) as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new WebhookException('No webhook signature matches: the body, the headers or the signing secret differ from what was signed.');
    }

    /**
     * Reads a delivery's event without verifying it. Prefer `unwrap()`, unless the signature was verified already.
     */
    public static function parseUnverified(string $body): WebhookEvent
    {
        $decoded = json_decode($body, true);
        $data = is_array($decoded) ? ($decoded['data'] ?? null) : null;

        if (! is_array($decoded) || ! is_array($data)
            || ! self::strings($decoded, ['type', 'id', 'created_at'])
            || ! self::strings($data, ['type', 'id'])
            || ! self::strings($data, self::OPTIONAL, optional: true)) {
            throw new WebhookException('Error parsing webhook body: it is not a webhook event.');
        }

        /** @var array{type: string, id: string, created_at: string, data: array{type: string, id: string, organization_id?: string, workspace_id?: string, session_thread_id?: string, vault_id?: string, enforcement_action_id?: string}} $decoded */
        return WebhookEvent::from($decoded);
    }

    /**
     * The `webhook-signature` value for a delivery: `v1,` and the signature's base64.
     */
    public function sign(string $id, int $timestamp, string $body): string
    {
        // verify() takes no other, so a signature with one could never be checked
        if ($timestamp < 1) {
            throw new WebhookException('A webhook is signed with a Unix timestamp in seconds, above 0.');
        }

        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $this->key->getValue(), true));
    }

    /**
     * The headers of a delivery of this body signed now, for a test: the id is the event's own, as the API sends it,
     * unless another is given.
     *
     * @return array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}
     */
    public function headers(string $body, ?string $id = null, ?int $timestamp = null): array
    {
        $decoded = json_decode($body, true);
        $id ??= is_array($decoded) && is_string($decoded['id'] ?? null) ? $decoded['id'] : 'msg_'.bin2hex(random_bytes(12));
        $timestamp ??= time();

        return [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => $this->sign($id, $timestamp, $body),
        ];
    }

    /**
     * A header's value whatever its case, the first of a list (as Symfony and PSR-7 keep them), null when missing or
     * blank.
     *
     * @param  array<array-key, mixed>  $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (is_string($key) && strcasecmp($key, $name) === 0) {
                $value = is_array($value) ? (array_values($value)[0] ?? null) : $value;

                return is_string($value) && trim($value) !== '' ? trim($value) : null;
            }
        }

        return null;
    }

    /**
     * Whether each key holds a string, or, when optional, is missing.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $keys
     */
    private static function strings(array $values, array $keys, bool $optional = false): bool
    {
        foreach ($keys as $key) {
            if ($optional && ! array_key_exists($key, $values)) {
                continue;
            }

            if (! is_string($values[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
