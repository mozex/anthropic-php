---
title: User Profiles
weight: 10
---

If your platform sends requests on behalf of its own customers, a user profile tells Anthropic which customer each request is for. A safety action, such as a restriction or a ban, can then apply to that one customer instead of your whole organization. You create a profile once per end customer, store its `uprof_` ID, and send it on every request you make for them. Profiles aren't billable.

## Creating a profile

```php
$profile = $client->userProfiles()->create([
    'name' => 'Acme Analytics, Inc.',
    'access_type' => 'passthrough',
    'external_user_details' => [
        'reference_id' => 'cust-8f2a1c',
        'country' => 'US',
    ],
]);

$profile->id;         // 'uprof_011CZkZCu8hGbp5mYRQgUmz9'
$profile->accessType; // 'passthrough'
$profile->name;       // 'Acme Analytics, Inc.'
$profile->externalUserDetails->referenceId; // 'cust-8f2a1c'
$profile->externalUserDetails->country;     // 'US'
```

`access_type` is `application` (the default) for a person who uses your product, or `passthrough` for a company you resell API access to. Every field is optional. In `external_user_details` you can send `reference_id` (your own ID for the customer), `country`, `entity_type`, `onboarded_at`, `account_status`, and `name_hash` and `email_hash` in place of a name or an address you can't share. `metadata` holds up to 16 keys of your own.

Creating isn't idempotent: every call makes a new profile, even with a `reference_id` that matches an existing one. Create it in your onboarding flow and store the `id` on your customer record.

## Attributing requests

Send the profile's ID through the `user_profile_id` option, on every request you make for that customer:

```php
$response = $client->withOptions(['user_profile_id' => $profile->id])->messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 1024,
    'messages' => [
        ['role' => 'user', 'content' => 'Hello, Claude'],
    ],
]);
```

It goes out as the `anthropic-user-profile-id` header, which works the same way on token counting and Message Batches (where it applies to every request in the batch). An ID that is malformed or belongs to another organization gets a `400`. When a single person in a `passthrough` company makes the request, send an identifier for them in the request's own `metadata.user_id` too.

Amazon Bedrock ignores the header and answers as if you'd sent no profile, so on [both Bedrock platforms](../reference/platforms.md#claude-in-amazon-bedrock) the client puts the ID in the body's `user_profile_id` instead. Leave the option out for Claude Opus 4.1 there: Bedrock can refuse that model's requests with a `400` when they carry an ID.

## Billing the customer

With [linked billing](https://platform.claude.com/docs/en/manage-claude/oauth-apps/linked-billing) (beta), a customer who linked their own Claude organization to your OAuth app can pay for the requests you make for them. `billing_policy` says who pays for each one:

```php
$response = $client->withOptions(['user_profile_id' => $profile->id])->messages()->create([
    'model' => 'claude-opus-5-6',
    'max_tokens' => 1024,
    'messages' => [
        ['role' => 'user', 'content' => 'Hello, Claude'],
    ],
    'billing_policy' => ['type' => 'billing_policy', 'bill_to' => 'user_profile'],
    'betas' => ['user-profiles-billing-2026-10-01'],
]);
```

You pay when `bill_to` is `self`, or without a `billing_policy`. The client has to authenticate as your app's operator service account, through [workload identity federation](../reference/credentials.md) for example; an API key that isn't bound to that account is refused. It works on the Messages API only: a batch can't bill a customer, and neither can a request that uses billable code execution.

When the customer can't be billed, the API refuses the request and never bills you instead. The [error code](../reference/error-handling.md#error-codes) says why:

| Code | Status | What to do |
|------|--------|------------|
| `linked_organization_spend_limit_reached` | 402 | The customer is out of credit or at a spend limit: ask them to raise it |
| `linked_organization_billing_unavailable` | 402 | Their organization can't be billed, or its credit ran out during the reply |
| `user_profile_billing_not_authorized` | 403 | The customer isn't linked, or no longer is; a new link can take 10 seconds |
| `user_profile_not_billable` | 403 | The request has the wrong credential, or their organization doesn't pay Anthropic directly |
| `linked_billing_required` | 403 | Your organization is limited to billing customers, so this request has to bill one |
| `user_profile_required` | 400 | `user_profile_id` is missing |

A 402 throws a `BillingException`. So does a stream cut short by one, though its status is 200 by then, and nobody pays for the part that was cut. To serve the customer at your own cost, send the request again with `bill_to` set to `self`.

## Checking for restrictions

A profile reports the enforcement actions Anthropic has open on the customer:

```php
$profile = $client->userProfiles()->retrieve('uprof_011CZkZCu8hGbp5mYRQgUmz9');

$profile->enforcementStatus; // 'unrestricted', 'pending', 'restricted' or 'banned'

foreach ($profile->enforcementActions ?? [] as $action) {
    $action->type;      // 'restriction' or 'ban'
    $action->reason;    // 'fraud_or_abuse'
    $action->action;    // 'verify' when the customer can clear it with an identity check, else null
    $action->openedAt;  // '2026-10-02T19:30:00Z'
    $action->expiresAt; // null when it has no end date
}
```

While an action is open, Anthropic refuses some or all of the requests that carry the profile's ID. On [Claude Platform on AWS](../reference/platforms.md#claude-platform-on-aws) these fields don't always report one: a profile can read `unrestricted`, with no action listed, while a restriction or a ban is open. `programs` holds the profile's standing in Anthropic's programs (`cyber` and `efs`), as an array; only `retrieve()` reports it in full.

To find the profiles that need attention, filter a list by status. A filtered page can be short, or even empty, and still have a next page, so walk it with `iterate()`:

```php
foreach ($client->userProfiles()->iterate(['enforcement_status' => ['restricted', 'banned']]) as $profile) {
    // ...
}
```

`list()` gives one page (up to `limit`, 1 to 100), with `order` and `order_by` (`created_at` or `name`), and `nextPage` for the next page's `page`.

## Updating and deleting

```php
$profile = $client->userProfiles()->update('uprof_011CZkZCu8hGbp5mYRQgUmz9', [
    'external_user_details' => ['account_status' => 'suspended'],
    'metadata' => ['plan' => 'enterprise'],
]);

$response = $client->userProfiles()->delete('uprof_011CZkZCu8hGbp5mYRQgUmz9');
$response->type;          // 'user_profile_deleted'
$response->userProfileId; // 'uprof_011CZkZCu8hGbp5mYRQgUmz9'
```

Each field you send replaces the stored one, and the rest stay as they are. `metadata` merges: a key you send overwrites, and an empty string removes it. A value set in `external_user_details` can be replaced but never cleared. An empty `metadata` or `external_user_details` array goes out as `{}`.

## Action URLs

An action URL sends the customer to Anthropic to act on their profile, such as enrolling in a program:

```php
$url = $client->userProfiles()->createActionUrl('uprof_011CZkZCu8hGbp5mYRQgUmz9', [
    'action' => ['type' => 'enroll_end_user'],
]);

$url->url;       // 'https://platform.claude.com/user-profiles/enrollment/M3J0bGJxZ2ppMnptbnB1'
$url->expiresAt; // '2026-03-15T10:15:00Z'
```

Anyone holding the URL can open it until it expires, so give it only to the customer. Claude Platform on AWS has no action URLs: call `createEnrollmentUrl($id)` there, which gives the enrollment link through the beta's own endpoint, with the `user-profiles-2026-08-18` header.

## Testing

Under `ClientFake`, the calls are recorded under `Anthropic\Resources\UserProfiles`, and the fakes answer with the reference's examples:

```php
use Anthropic\Resources\UserProfiles;
use Anthropic\Responses\UserProfiles\UserProfileResponse;
use Anthropic\Testing\ClientFake;

$client = new ClientFake([
    UserProfileResponse::fake(['enforcement_status' => 'banned']),
]);

$client->userProfiles()->retrieve('uprof_011CZkZCu8hGbp5mYRQgUmz9')->enforcementStatus; // 'banned'

$client->assertSent(UserProfiles::class, fn (string $method) => $method === 'retrieve');
```

---

For the full API reference, see the [user profiles guide](https://platform.claude.com/docs/en/manage-claude/user-profiles) and the [user profiles endpoint reference](https://platform.claude.com/docs/en/api/user_profiles/create) on the Anthropic docs.
