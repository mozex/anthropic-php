<?php

declare(strict_types=1);

use Anthropic\Responses\Agents\AgentResponse;
use Anthropic\Responses\Batches\BatchResponse;
use Anthropic\Responses\Batches\BatchResultResponse;
use Anthropic\Responses\Completions\CreateResponse as CompletionsCreateResponse;
use Anthropic\Responses\Completions\CreateStreamedResponse as CompletionsCreateStreamedResponse;
use Anthropic\Responses\Completions\StreamResponse as CompletionsStreamResponse;
use Anthropic\Responses\Environments\EnvironmentResponse;
use Anthropic\Responses\Files\FileResponse;
use Anthropic\Responses\Messages\CreateResponse as MessagesCreateResponse;
use Anthropic\Responses\Messages\CreateStreamedResponse as MessagesCreateStreamedResponse;
use Anthropic\Responses\Messages\StreamResponse as MessagesStreamResponse;
use Anthropic\Responses\Models\RetrieveResponse;
use Anthropic\Responses\Organization\AnalyticsUsageListResponse;
use Anthropic\Responses\Organization\ApiKeyResponse;
use Anthropic\Responses\Organization\ExternalKeyResponse;
use Anthropic\Responses\Organization\FederationRuleResponse;
use Anthropic\Responses\Organization\ServiceAccountResponse;
use Anthropic\Responses\Organization\WorkspaceResponse;
use Anthropic\Responses\Sessions\SessionEventStream;
use Anthropic\Responses\Sessions\SessionResponse;
use Anthropic\Responses\Skills\SkillResponse;
use Anthropic\Responses\UserProfiles\UserProfileResponse;

class SubclassedMessagesCreateResponse extends MessagesCreateResponse {}

class SubclassedMessagesCreateStreamedResponse extends MessagesCreateStreamedResponse {}

class SubclassedCompletionsCreateResponse extends CompletionsCreateResponse {}

class SubclassedCompletionsCreateStreamedResponse extends CompletionsCreateStreamedResponse {}

class SubclassedBatchResponse extends BatchResponse {}

class SubclassedBatchResultResponse extends BatchResultResponse {}

class SubclassedSessionEventStream extends SessionEventStream {}

class SubclassedFileResponse extends FileResponse {}

class SubclassedSkillResponse extends SkillResponse {}

class SubclassedUserProfileResponse extends UserProfileResponse {}

class SubclassedApiKeyResponse extends ApiKeyResponse {}

class SubclassedWorkspaceResponse extends WorkspaceResponse {}

class SubclassedAnalyticsUsageListResponse extends AnalyticsUsageListResponse {}

class SubclassedServiceAccountResponse extends ServiceAccountResponse {}

class SubclassedFederationRuleResponse extends FederationRuleResponse {}

class SubclassedExternalKeyResponse extends ExternalKeyResponse {}

class SubclassedAgentResponse extends AgentResponse {}

class SubclassedEnvironmentResponse extends EnvironmentResponse {}

class SubclassedSessionResponse extends SessionResponse {}

class SubclassedRetrieveResponse extends RetrieveResponse {}

test('a subclass of a response fakes from its parent fixture', function (string $subclass, string $parent) {
    $fake = $subclass::fake();

    expect($fake)
        ->toBeInstanceOf($parent)
        ->toArray()->toBe($parent::fake()->toArray());
})->with([
    'messages' => [SubclassedMessagesCreateResponse::class, MessagesCreateResponse::class],
    'completions' => [SubclassedCompletionsCreateResponse::class, CompletionsCreateResponse::class],
    'batches' => [SubclassedBatchResponse::class, BatchResponse::class],
    'files' => [SubclassedFileResponse::class, FileResponse::class],
    'models' => [SubclassedRetrieveResponse::class, RetrieveResponse::class],
    'skills' => [SubclassedSkillResponse::class, SkillResponse::class],
    'user profiles' => [SubclassedUserProfileResponse::class, UserProfileResponse::class],
    'agents' => [SubclassedAgentResponse::class, AgentResponse::class],
    'environments' => [SubclassedEnvironmentResponse::class, EnvironmentResponse::class],
    'sessions' => [SubclassedSessionResponse::class, SessionResponse::class],
    'organization' => [SubclassedApiKeyResponse::class, ApiKeyResponse::class],
    'workspaces' => [SubclassedWorkspaceResponse::class, WorkspaceResponse::class],
    'usage and cost' => [SubclassedAnalyticsUsageListResponse::class, AnalyticsUsageListResponse::class],
    'service accounts' => [SubclassedServiceAccountResponse::class, ServiceAccountResponse::class],
    'federation' => [SubclassedFederationRuleResponse::class, FederationRuleResponse::class],
    'external keys' => [SubclassedExternalKeyResponse::class, ExternalKeyResponse::class],
]);

test('a subclass of a streamed response fakes from its parent fixture', function (string $subclass, string $stream) {
    $fake = $subclass::fake();

    expect($fake)->toBeInstanceOf($stream)
        ->and(iterator_to_array($fake->getIterator()))->not->toBeEmpty();
})->with([
    'messages' => [SubclassedMessagesCreateStreamedResponse::class, MessagesStreamResponse::class],
    'completions' => [SubclassedCompletionsCreateStreamedResponse::class, CompletionsStreamResponse::class],
]);

test('a subclass of batch results fakes from its parent fixture', function () {
    $fake = SubclassedBatchResultResponse::fake();

    expect($fake)->toBeInstanceOf(BatchResultResponse::class)
        ->and(iterator_to_array($fake->getIterator()))->not->toBeEmpty();
});

test('a subclass of a session\'s stream fakes from its parent fixture', function () {
    $fake = SubclassedSessionEventStream::fake();

    expect($fake)->toBeInstanceOf(SessionEventStream::class)
        ->and(iterator_to_array($fake->getIterator()))->toHaveCount(3);
});
