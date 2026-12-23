---
title: Webhooks
weight: 10
---

Anthropic can tell your app when something happens instead of you polling for it: a Managed Agents session goes idle, an agent or a vault changes, your KMS starts refusing one of your encryption keys, or Anthropic opens or resolves an enforcement action on one of your [user profiles](./user-profiles.md). You register an HTTPS endpoint in the Console for Managed Agents events, or with the Admin API's organization webhooks for the events about your encryption keys (`external_key.*`), your storage buckets (`external_storage.*`) and your user profiles (which Anthropic doesn't send yet), and Anthropic posts each event to it, signed with the endpoint's `whsec_` secret. Webhooks are in beta.

## Verifying a delivery

`Anthropic::webhook()` builds a verifier from the signing secret you got when you created the endpoint, or from the `ANTHROPIC_WEBHOOK_SIGNING_KEY` environment variable when you pass none. `unwrap()` checks the delivery and reads its event:

```php
use Anthropic\Exceptions\WebhookException;

$webhook = Anthropic::webhook(); // or Anthropic::webhook('whsec_...')

try {
    $event = $webhook->unwrap(file_get_contents('php://input'), getallheaders());
} catch (WebhookException) {
    http_response_code(400);
    exit;
}

http_response_code(204);
```

Pass the raw body, exactly as it arrived. The signature covers its bytes, so a body you decode and encode again won't verify. The headers can come in any case, as strings or as lists (the shape Symfony's `$request->headers->all()` and PSR-7's `getHeaders()` give).

`unwrap()` throws a `WebhookException` when a `webhook-*` header is missing, when no signature matches the body, or when the delivery was signed more than five minutes ago or ahead. A forged request fails, and so does one replayed more than five minutes later; a replay inside that window carries an event `id` you've handled already, so deduplicate on it (see the delivery rules below). The verifier itself throws when the secret isn't a `whsec_` value.

## Reading the event

An event carries IDs, not the objects it's about:

```php
$event->id;        // 'whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c'
$event->createdAt; // '2026-10-15T17:02:41Z'

$event->data->type;                // 'user_profile.enforcement_action_opened'
$event->data->id;                  // 'uprof_011CZkZCu8hGbp5mYRQgUmz9'
$event->data->enforcementActionId; // 'enac_011CZkZEq4TnWb7xLfRgPm2v'
$event->data->organizationId;      // 'org_011CZkZBj9RsYd3wNcHvKq6t'
$event->data->workspaceId;         // null: a user profile belongs to the organization
```

`data->id` is the ID of the resource the `type` starts with: the profile's here, the session's on a `session.*` event. The API deprecates the `id` field in favor of one named after the resource (`user_profile_id`, `session_id`), and `data->id` reads whichever of the two arrives.

The named fields are properties too: `sessionId`, `agentId`, `vaultId`, `vaultCredentialId`, `deploymentId`, `deploymentRunId`, `environmentId`, `memoryStoreId`, `userProfileId`, `externalKeyId` and `externalStorageId`, plus `sessionThreadId` on the `session.thread_*` events. Each is null on an event that doesn't carry it. `toArray()` gives the event as it came, including a field this client doesn't know yet.

To see what changed, fetch the resource:

```php
if (str_starts_with($event->data->type, 'user_profile.')) {
    $profile = $client->userProfiles()->retrieve($event->data->id);

    $profile->enforcementStatus; // 'restricted'
}
```

A resource deleted since the event answers with a `NotFoundException`, so catch it where you delete your own.

Answer with any `2xx` quickly and do slow work afterwards: organization webhooks give you five seconds. A redirect disables the endpoint at once, and an endpoint that keeps failing is disabled too.

## Delivery rules

- **Duplicates:** a retry sends the same event again, with the same `$event->id` (also the `webhook-id` header). Deduplicate on it.
- **Order:** events can arrive late or out of order, so act on the resource's current state, not on the order of events.
- **Retries:** a failed delivery is retried a few times, then dropped. To catch up, list the resources (profiles filtered by `enforcement_status`, for example).
- **Time:** the `webhook-timestamp` header is the delivery attempt's, signed again on each retry; `createdAt` is when the event happened.

## Reading without verifying

`Webhook::parseUnverified($body)` reads an event without a secret, for a body whose signature you verified another way. It throws a `WebhookException` for a body that isn't an event.

## Testing

`headers()` signs a body as Anthropic would, so a test can send a delivery your code accepts:

```php
use Anthropic\Webhooks\Webhook;

$webhook = new Webhook('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw');
$body = json_encode([
    'type' => 'event',
    'id' => 'whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c',
    'created_at' => '2026-10-15T17:02:41Z',
    'data' => ['type' => 'user_profile.enforcement_action_opened', 'id' => 'uprof_011CZkZCu8hGbp5mYRQgUmz9'],
]);

$headers = $webhook->headers($body); // webhook-id, webhook-timestamp and webhook-signature, signed now

$event = $webhook->unwrap($body, $headers);
```

`sign($id, $timestamp, $body)` gives the `webhook-signature` value alone. To replay a delivery captured earlier, build the verifier with a wider window: `new Webhook($secret, tolerance: 86400)`.

---

For every event type, see the [Managed Agents webhooks guide](https://platform.claude.com/docs/en/managed-agents/webhooks) and the [organization webhooks guide](https://platform.claude.com/docs/en/manage-claude/organization-webhooks) on the Anthropic docs.
