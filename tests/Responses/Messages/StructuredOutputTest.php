<?php

declare(strict_types=1);

use Anthropic\Exceptions\StructuredOutputException;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse;
use Anthropic\Schema\Schema;
use Anthropic\Testing\Blocks;

/**
 * The structured outputs page's reply to its contact extraction, in a response.
 *
 * @param  array<string, mixed>  $overrides
 */
function structuredReply(array $overrides = []): CreateResponse
{
    // the page's JSON, in the default fake's envelope
    return CreateResponse::fake(['content' => [Blocks::text("{\n  \"name\": \"John Smith\",\n  \"email\": \"john@example.com\",\n  \"plan_interest\": \"Enterprise\",\n  \"demo_requested\": true\n}")], ...$overrides]);
}

/**
 * The page's reply without a required property, in a response.
 */
function incompleteStructuredReply(): CreateResponse
{
    // composed: the page's reply without demo_requested
    return CreateResponse::fake(['content' => [Blocks::text('{"name": "John Smith", "email": "john@example.com", "plan_interest": "Enterprise"}')]]);
}

test('parse() builds the class from the reply', function () {
    $contact = structuredReply()->parse(StructuredContact::class);

    expect($contact)->toBeInstanceOf(StructuredContact::class)
        ->and($contact->name)->toBe('John Smith')
        ->and($contact->plan_interest)->toBe(SchemaPlan::Enterprise)
        ->and($contact->demo_requested)->toBeTrue();
});

test('parse() with a schema array gives the checked value', function () {
    $schema = Schema::of(SchemaContact::class);

    expect(structuredReply()->parse($schema))->toBe(['name' => 'John Smith', 'email' => 'john@example.com', 'plan_interest' => 'Enterprise', 'demo_requested' => true]);
});

test('parse() reads the last text block, after thinking', function () {
    $response = CreateResponse::fake(['content' => [
        Blocks::thinking('I need to find the GCD of 1071 and 462 using the Euclidean algorithm.'),
        structuredReply()->toArray()['content'][0],
    ]]);

    expect($response->parse(SchemaContact::class)->email)->toBe('john@example.com');
});

test('parse() throws on a refusal, a cut-off reply, no JSON, and a reply the schema rejects', function (Closure $response, string $reason) {
    try {
        $response()->parse(SchemaContact::class);
        $this->fail('parse() went through.');
    } catch (StructuredOutputException $e) {
        expect($e->reason)->toBe($reason);
    }
})->with([
    'a refusal' => [fn () => structuredReply(['stop_reason' => 'refusal']), 'refusal'],
    'max_tokens' => [fn () => structuredReply(['stop_reason' => 'max_tokens']), 'max_tokens'],
    // the default fake's text
    'no JSON' => [fn () => CreateResponse::fake(), 'no_json'],
    'a rejected reply' => [fn () => incompleteStructuredReply(), 'invalid'],
]);

test('a rejected reply names what is wrong', function () {
    expect(fn () => incompleteStructuredReply()->parse(SchemaContact::class))->toThrow(StructuredOutputException::class, '$.demo_requested: is required');
});

test('parse() on a stream reads it to the end, then parses its message', function () {
    expect(CreateStreamedResponse::fake(structuredReply())->parse(StructuredContact::class)->plan_interest)->toBe(SchemaPlan::Enterprise);
});

test('parse() on a refused stream throws', function () {
    expect(fn () => CreateStreamedResponse::fake(structuredReply(['stop_reason' => 'refusal']))->parse(SchemaContact::class))
        ->toThrow(StructuredOutputException::class, 'refused');
});

test('parse() given the format itself checks the reply against its schema', function () {
    expect(fn () => incompleteStructuredReply()->parse(Schema::format(SchemaContact::class)))->toThrow(StructuredOutputException::class, '$.demo_requested: is required');
});

test('parse() with a schema array gives its enum strings in their declared case', function () {
    $schema = ['type' => 'object', 'properties' => ['plan_interest' => ['type' => 'string', 'enum' => ['enterprise', 'free']]]];

    expect(structuredReply()->parse($schema)['plan_interest'])->toBe('enterprise');
});
