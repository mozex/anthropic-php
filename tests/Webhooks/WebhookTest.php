<?php

declare(strict_types=1);

use Anthropic\Exceptions\WebhookException;
use Anthropic\Webhooks\Webhook;
use Anthropic\Webhooks\WebhookEvent;

// The signing vectors are Standard Webhooks' (libraries/javascript/src/webhook.test.ts: its key, message ID, timestamp,
// payloads and expected signatures); the events are the webhooks guides' examples.

const WEBHOOK_KEY = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

const WEBHOOK_MESSAGE_ID = 'msg_p5jXN8AQM9LWM0D4loKWxJek';

/**
 * The organization webhooks guide's event: a user profile's enforcement action, with no workspace.
 */
function webhookOrganizationEvent(): string
{
    return '{"type":"event","id":"whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c","created_at":"2026-10-15T17:02:41Z","data":{"type":"user_profile.enforcement_action_opened","id":"uprof_011CZkZCu8hGbp5mYRQgUmz9","enforcement_action_id":"enac_011CZkZEq4TnWb7xLfRgPm2v","organization_id":"org_011CZkZBj9RsYd3wNcHvKq6t"}}';
}

/**
 * The Managed Agents webhooks guide's event, its truncated IDs without the dots.
 */
function webhookSessionEvent(): string
{
    return '{"type":"event","id":"whe_9d5c1f7e","created_at":"2026-03-18T14:05:22Z","data":{"type":"session.status_idled","id":"sesn_01XYZ","organization_id":"8a3d2f1e-","workspace_id":"c7b0e4d9-"}}';
}

test('a signature matches the Standard Webhooks known-answer vectors, with or without the secret\'s prefix', function () {
    $bytes = implode('', array_map(chr(...), range(0, 255)));

    expect((new Webhook(WEBHOOK_KEY))->sign(WEBHOOK_MESSAGE_ID, 1614265330, '{"test": 2432232314}'))->toBe('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=')
        ->and((new Webhook('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'))->sign(WEBHOOK_MESSAGE_ID, 1614265330, '{"test": 2432232314}'))->toBe('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=')
        // every byte value, so not UTF-8: the bytes are signed as they are
        ->and((new Webhook(WEBHOOK_KEY))->sign(WEBHOOK_MESSAGE_ID, 1614265330, $bytes))->toBe('v1,sEcZ042G8Crqgxbybb3y0eDxQR3TcfYsk11I1XULhSI=');
});

test('the vector verifies when its time is within the tolerance', function () {
    $headers = ['webhook-id' => WEBHOOK_MESSAGE_ID, 'webhook-timestamp' => '1614265330', 'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE='];

    (new Webhook(WEBHOOK_KEY, tolerance: time() - 1614265330 + 60))->verify('{"test": 2432232314}', $headers);

    expect(fn () => (new Webhook(WEBHOOK_KEY))->verify('{"test": 2432232314}', $headers))->toThrow(WebhookException::class, 'too old');
});

test('a delivery verifies with its headers in any case and in the shapes frameworks keep them', function () {
    $webhook = new Webhook(WEBHOOK_KEY);
    $headers = $webhook->headers(webhookSessionEvent());

    $webhook->verify(webhookSessionEvent(), $headers);
    // getallheaders() capitalizes, Symfony and PSR-7 keep lists
    $webhook->verify(webhookSessionEvent(), array_combine(array_map(ucwords(...), array_keys($headers)), $headers));
    $webhook->verify(webhookSessionEvent(), array_map(fn (string $value): array => [$value], $headers));

    expect($headers['webhook-id'])->toBe('whe_9d5c1f7e')
        ->and($webhook->headers('{}')['webhook-id'])->toStartWith('msg_')
        ->and($webhook->headers('{}', WEBHOOK_MESSAGE_ID, 1614265330)['webhook-id'])->toBe(WEBHOOK_MESSAGE_ID);
});

test('one matching signature among several is enough, and others are skipped', function () {
    $webhook = new Webhook(WEBHOOK_KEY);
    $headers = $webhook->headers(webhookSessionEvent());
    $valid = $headers['webhook-signature'];

    // Standard Webhooks' cases: a rotated secret's signatures beside the valid one, malformed ones, another version
    $webhook->verify(webhookSessionEvent(), [...$headers, 'webhook-signature' => "v1,Ceo5qEr07ixe2NLpvHk3FH9bwy/WavXrAFQ/9tdO6mc= v2,Ceo5qEr07ixe2NLpvHk3FH9bwy/WavXrAFQ/9tdO6mc= {$valid}"]);
    $webhook->verify(webhookSessionEvent(), [...$headers, 'webhook-signature' => "v1 v1,not-base64! {$valid}"]);

    expect(fn () => $webhook->verify(webhookSessionEvent(), [...$headers, 'webhook-signature' => 'v2,'.substr($valid, 3)]))->toThrow(WebhookException::class, 'No webhook signature matches')
        ->and(fn () => $webhook->verify(webhookSessionEvent(), [...$headers, 'webhook-signature' => 'v1,']))->toThrow(WebhookException::class, 'No webhook signature matches');
});

test('the first of a header sent several times is the one read', function () {
    $webhook = new Webhook(WEBHOOK_KEY);
    $headers = $webhook->headers(webhookSessionEvent());

    $webhook->verify(webhookSessionEvent(), [...$headers, 'webhook-id' => [$headers['webhook-id'], 'whe_other']]);

    expect(fn () => $webhook->verify(webhookSessionEvent(), [...$headers, 'webhook-id' => ['whe_other', $headers['webhook-id']]]))->toThrow(WebhookException::class, 'No webhook signature matches');
});

test('a delivery is refused when anything signed differs, a header is missing, or its time is out of the tolerance', function (Closure $tamper, string $message) {
    $webhook = new Webhook(WEBHOOK_KEY);

    expect(fn () => $webhook->verify(...$tamper($webhook)))->toThrow(WebhookException::class, $message);
})->with([
    'another body' => [fn (Webhook $webhook) => [webhookSessionEvent().' ', $webhook->headers(webhookSessionEvent())], 'No webhook signature matches'],
    'another ID' => [fn (Webhook $webhook) => [webhookSessionEvent(), [...$webhook->headers(webhookSessionEvent()), 'webhook-id' => WEBHOOK_MESSAGE_ID]], 'No webhook signature matches'],
    'another key' => [fn (Webhook $webhook) => [webhookSessionEvent(), (new Webhook('whsec_aaaaaaaaaa'))->headers(webhookSessionEvent())], 'No webhook signature matches'],
    'no ID' => [fn (Webhook $webhook) => [webhookSessionEvent(), array_diff_key($webhook->headers(webhookSessionEvent()), ['webhook-id' => true])], 'carries the webhook-id, webhook-timestamp and webhook-signature headers'],
    'no timestamp' => [fn (Webhook $webhook) => [webhookSessionEvent(), array_diff_key($webhook->headers(webhookSessionEvent()), ['webhook-timestamp' => true])], 'carries the webhook-id'],
    'no signature' => [fn (Webhook $webhook) => [webhookSessionEvent(), [...$webhook->headers(webhookSessionEvent()), 'webhook-signature' => ' ']], 'carries the webhook-id'],
    'a timestamp that isn\'t one' => [fn (Webhook $webhook) => [webhookSessionEvent(), [...$webhook->headers(webhookSessionEvent()), 'webhook-timestamp' => 'hello']], 'a Unix timestamp'],
    'a timestamp with a leading zero' => [fn (Webhook $webhook) => [webhookSessionEvent(), [...$webhook->headers(webhookSessionEvent()), 'webhook-timestamp' => '0'.time()]], 'a Unix timestamp'],
    'a timestamp with more after it' => [fn (Webhook $webhook) => [webhookSessionEvent(), [...$webhook->headers(webhookSessionEvent()), 'webhook-timestamp' => time().'abc']], 'a Unix timestamp'],
    // ten seconds past the window, so a clock ticking between signing and verifying can't bring it back in
    'too old' => [fn (Webhook $webhook) => [webhookSessionEvent(), $webhook->headers(webhookSessionEvent(), timestamp: time() - 310)], 'too old'],
    'too new' => [fn (Webhook $webhook) => [webhookSessionEvent(), $webhook->headers(webhookSessionEvent(), timestamp: time() + 310)], 'too new'],
    'an ID as an empty list' => [fn (Webhook $webhook) => [webhookSessionEvent(), [...$webhook->headers(webhookSessionEvent()), 'webhook-id' => []]], 'carries the webhook-id'],
    'a signature that isn\'t text' => [fn (Webhook $webhook) => [webhookSessionEvent(), [...$webhook->headers(webhookSessionEvent()), 'webhook-signature' => [5]]], 'carries the webhook-id'],
]);

test('a secret that isn\'t one is refused as the verifier is built', function (string $secret) {
    expect(fn () => new Webhook($secret))->toThrow(WebhookException::class, "A webhook signing secret is the endpoint's whsec_ value");
})->with(['empty' => [''], 'the prefix alone' => ['whsec_'], 'not base64' => ['whsec_not base64!']]);

test('a secret padded with spaces is taken, and a negative tolerance or a timestamp below 1 is refused', function () {
    expect((new Webhook(' '.WEBHOOK_KEY."\n"))->sign(WEBHOOK_MESSAGE_ID, 1614265330, '{"test": 2432232314}'))->toBe('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=')
        ->and(fn () => new Webhook(WEBHOOK_KEY, tolerance: -1))->toThrow(WebhookException::class, 'A webhook tolerance is a number of seconds of at least 0.')
        ->and(fn () => (new Webhook(WEBHOOK_KEY))->headers('{}', timestamp: 0))->toThrow(WebhookException::class, 'above 0');
});

test('unwrap() verifies a delivery and reads its event, every field kept', function () {
    $webhook = new Webhook(WEBHOOK_KEY);

    $organization = $webhook->unwrap(webhookOrganizationEvent(), $webhook->headers(webhookOrganizationEvent()));
    $session = $webhook->unwrap(webhookSessionEvent(), $webhook->headers(webhookSessionEvent()));

    expect($organization)->toBeInstanceOf(WebhookEvent::class)
        ->type->toBe('event')
        ->id->toBe('whe_4f2a9c1e7b3d5a8f0e6c2b9d1a7f3e5c')
        ->createdAt->toBe('2026-10-15T17:02:41Z')
        ->and($organization->data)
        ->type->toBe('user_profile.enforcement_action_opened')
        ->id->toBe('uprof_011CZkZCu8hGbp5mYRQgUmz9')
        ->enforcementActionId->toBe('enac_011CZkZEq4TnWb7xLfRgPm2v')
        ->organizationId->toBe('org_011CZkZBj9RsYd3wNcHvKq6t')
        ->workspaceId->toBeNull()
        ->sessionThreadId->toBeNull()
        ->vaultId->toBeNull()
        ->and($organization->toArray())->toBe(json_decode(webhookOrganizationEvent(), true))
        ->and($session->data->type)->toBe('session.status_idled')
        ->and($session->data->workspaceId)->toBe('c7b0e4d9-')
        ->and($session->toArray())->toBe(json_decode(webhookSessionEvent(), true));
});

test('parseUnverified() reads an event without a secret, and refuses a body that isn\'t one', function () {
    // composed: a field this client doesn't type yet stands for one the API adds
    $event = Webhook::parseUnverified(substr(webhookSessionEvent(), 0, -1).',"future_field":"value"}');

    expect($event->data->id)->toBe('sesn_01XYZ')
        ->and($event->toArray()['future_field'])->toBe('value')
        ->and(fn () => Webhook::parseUnverified('not a json string'))->toThrow(WebhookException::class, 'Error parsing webhook body')
        ->and(fn () => Webhook::parseUnverified('{"type":"event","id":"whe_9d5c1f7e","created_at":"2026-03-18T14:05:22Z"}'))->toThrow(WebhookException::class, 'Error parsing webhook body')
        // composed: an event that doesn't say what it's about
        ->and(fn () => Webhook::parseUnverified('{"type":"event","id":"whe_9d5c1f7e","created_at":"2026-03-18T14:05:22Z","data":{"id":"sesn_01XYZ"}}'))->toThrow(WebhookException::class, 'Error parsing webhook body')
        ->and(fn () => (new Webhook(WEBHOOK_KEY))->unwrap('not a json string', (new Webhook(WEBHOOK_KEY))->headers('not a json string')))->toThrow(WebhookException::class, 'Error parsing webhook body');
});

test('the data\'s id is the resource its type names, with or without the deprecated field, never added to toArray()', function (string $type, array $fields, string $property) {
    // composed: the fields the webhooks reference gives each type, without the `id` it deprecates
    $body = ['type' => 'event', 'id' => 'whe_9d5c1f7e', 'created_at' => '2026-03-18T14:05:22Z', 'data' => ['type' => $type, ...$fields, 'organization_id' => '8a3d2f1e-']];
    $webhook = new Webhook(WEBHOOK_KEY);
    $json = json_encode($body, JSON_THROW_ON_ERROR);

    $event = $webhook->unwrap($json, $webhook->headers($json));
    $body['data']['id'] = 'the_deprecated_one';
    $deprecated = Webhook::parseUnverified(json_encode($body, JSON_THROW_ON_ERROR));
    unset($body['data']['id']);

    expect($event->data->id)->toBe('the_resource')
        ->and($event->data->{$property})->toBe('the_resource')
        ->and($event->toArray())->toBe($body)
        ->and($deprecated->data->id)->toBe('the_deprecated_one')
        ->and($deprecated->toArray()['data']['id'])->toBe('the_deprecated_one');
})->with([
    'agent' => ['agent.updated', ['agent_id' => 'the_resource'], 'agentId'],
    'deployment' => ['deployment.paused', ['deployment_id' => 'the_resource'], 'deploymentId'],
    'deployment run' => ['deployment_run.failed', ['deployment_run_id' => 'the_resource'], 'deploymentRunId'],
    'environment' => ['environment.archived', ['environment_id' => 'the_resource'], 'environmentId'],
    'external key' => ['external_key.failed', ['external_key_id' => 'the_resource'], 'externalKeyId'],
    'external storage' => ['external_storage.recovered', ['external_storage_id' => 'the_resource'], 'externalStorageId'],
    'memory store' => ['memory_store.deleted', ['memory_store_id' => 'the_resource'], 'memoryStoreId'],
    'session' => ['session.status_idled', ['session_id' => 'the_resource'], 'sessionId'],
    // the session's, not the thread's
    'session thread' => ['session.thread_idled', ['session_thread_id' => 'sthr_01XYZ', 'session_id' => 'the_resource'], 'sessionId'],
    'user profile' => ['user_profile.enforcement_action_opened', ['enforcement_action_id' => 'enac_011CZkZEq4TnWb7xLfRgPm2v', 'user_profile_id' => 'the_resource'], 'userProfileId'],
    'vault' => ['vault.created', ['vault_id' => 'the_resource'], 'vaultId'],
    // the credential's, not its vault's
    'vault credential' => ['vault_credential.refresh_failed', ['vault_id' => 'vlt_01XYZ', 'vault_credential_id' => 'the_resource'], 'vaultCredentialId'],
]);

test('a data field that is null or isn\'t text reads as null and stays in toArray(), so a signed event is never refused for one', function () {
    // composed: the guide's event with fields as no reference shows them, and a type this client doesn't know
    $body = '{"type":"event","id":"whe_9d5c1f7e","created_at":"2026-03-18T14:05:22Z","data":{"type":"future_thing","id":null,"organization_id":null,"workspace_id":5,"session_id":["sesn_01XYZ"]}}';
    $webhook = new Webhook(WEBHOOK_KEY);

    $event = $webhook->unwrap($body, $webhook->headers($body));

    expect($event->data)
        ->type->toBe('future_thing')
        ->id->toBeNull()
        ->organizationId->toBeNull()
        ->workspaceId->toBeNull()
        ->sessionId->toBeNull()
        ->and($event->toArray())->toBe(json_decode($body, true));
});

test('Anthropic::webhook() takes the secret, or reads ANTHROPIC_WEBHOOK_SIGNING_KEY', function () {
    $name = 'ANTHROPIC_WEBHOOK_SIGNING_KEY';
    // the variable as the shell may have it, set aside for the test and put back after
    $saved = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
    unset($_ENV[$name], $_SERVER[$name]);
    putenv($name);

    try {
        expect(fn () => Anthropic::webhook())->toThrow(WebhookException::class, 'set ANTHROPIC_WEBHOOK_SIGNING_KEY');

        $_ENV[$name] = WEBHOOK_KEY;
        $fromEnvironment = Anthropic::webhook();
    } finally {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
        [$env, $server, $process] = $saved;

        if ($env !== null) {
            $_ENV[$name] = $env;
        }

        if ($server !== null) {
            $_SERVER[$name] = $server;
        }

        if ($process !== false) {
            putenv("{$name}={$process}");
        }
    }

    expect($fromEnvironment->sign(WEBHOOK_MESSAGE_ID, 1614265330, '{"test": 2432232314}'))->toBe(Anthropic::webhook(WEBHOOK_KEY)->sign(WEBHOOK_MESSAGE_ID, 1614265330, '{"test": 2432232314}'))
        ->and(print_r(new Webhook(WEBHOOK_KEY), true))->not->toContain('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw')
        // nor a queue's payload: the secret stays where it's configured
        ->and(fn () => serialize(new Webhook(WEBHOOK_KEY)))->toThrow(Exception::class, 'SensitiveParameterValue');
});
