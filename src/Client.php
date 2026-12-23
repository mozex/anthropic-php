<?php

declare(strict_types=1);

namespace Anthropic;

use Anthropic\Contracts\ClientContract;
use Anthropic\Contracts\TransporterContract;
use Anthropic\Resources\Agents;
use Anthropic\Resources\Batches;
use Anthropic\Resources\Completions;
use Anthropic\Resources\Environments;
use Anthropic\Resources\Files;
use Anthropic\Resources\Messages;
use Anthropic\Resources\Models;
use Anthropic\Resources\Organization;
use Anthropic\Resources\Raw;
use Anthropic\Resources\Sessions;
use Anthropic\Resources\Skills;
use Anthropic\Resources\UserProfiles;
use Anthropic\Responses\Raw\RawResponse;
use Anthropic\ValueObjects\ClientSettings;
use SensitiveParameter;

class Client implements ClientContract
{
    /**
     * Creates a Client instance with the given API token.
     */
    public function __construct(private readonly TransporterContract $transporter)
    {
        // ..
    }

    /**
     * The Text Completions API is a legacy API. We recommend using the Messages API going forward.
     *
     * @see https://platform.claude.com/docs/en/api/completions/create
     * @deprecated The Text Completions API is deprecated. Use messages() instead.
     */
    public function completions(): Completions
    {
        return new Completions($this->transporter);
    }

    /**
     * Send a structured list of input messages with text and/or image content, and the model will
     * generate the next message in the conversation.
     *
     * @see https://platform.claude.com/docs/en/api/messages/create
     */
    public function messages(): Messages
    {
        return new Messages($this->transporter);
    }

    /**
     * List and retrieve information about available models.
     *
     * @see https://platform.claude.com/docs/en/api/models
     */
    public function models(): Models
    {
        return new Models($this->transporter);
    }

    /**
     * Create, retrieve, list, cancel, and delete Message Batches.
     *
     * @see https://platform.claude.com/docs/en/api/messages/batches/create
     */
    public function batches(): Batches
    {
        return new Batches($this->transporter);
    }

    /**
     * Upload, list, retrieve, download, and delete files.
     *
     * @see https://platform.claude.com/docs/en/build-with-claude/files
     */
    public function files(): Files
    {
        return new Files($this->transporter);
    }

    /**
     * Create, list, retrieve and delete custom skills and their versions.
     *
     * @see https://platform.claude.com/docs/en/build-with-claude/skills-guide
     */
    public function skills(): Skills
    {
        return new Skills($this->transporter);
    }

    /**
     * Create, list, retrieve, update and delete the user profiles that attribute requests to end customers.
     *
     * @see https://platform.claude.com/docs/en/manage-claude/user-profiles
     */
    public function userProfiles(): UserProfiles
    {
        return new UserProfiles($this->transporter);
    }

    /**
     * Create, list, retrieve, update and archive the agents Claude Managed Agents run, and list their versions.
     *
     * @see https://platform.claude.com/docs/en/managed-agents/agent-setup
     */
    public function agents(): Agents
    {
        return new Agents($this->transporter);
    }

    /**
     * Create, list, retrieve, update, archive and delete the environments that sessions run in.
     *
     * @see https://platform.claude.com/docs/en/managed-agents/environments
     */
    public function environments(): Environments
    {
        return new Environments($this->transporter);
    }

    /**
     * Start, list, retrieve, update, archive and delete the sessions of your agents, and manage what they have mounted.
     *
     * @see https://platform.claude.com/docs/en/managed-agents/sessions
     */
    public function sessions(): Sessions
    {
        return new Sessions($this->transporter);
    }

    /**
     * The Admin API: the organization, its members, workspaces, invites, API keys, rate limits, service accounts,
     * workload identity federation, external keys and compliance settings, and its usage and cost. It takes an Admin
     * API key (`sk-ant-admin...`), an `org:admin` OAuth token, or a personal or service account key that isn't scoped
     * to a workspace, so build the client with one; the service account and federation calls take only the
     * `org:admin` token.
     *
     * @see https://platform.claude.com/docs/en/manage-claude/admin-api
     */
    public function organization(): Organization
    {
        return new Organization($this->transporter);
    }

    /**
     * Returns a client whose requests also carry these options: `headers`, `query`, `betas`, `api_version`,
     * `workspace_id`, `user_profile_id` and `max_retries`. The client it's called on is left unchanged.
     *
     * @param  array<string, mixed>  $options
     */
    public function withOptions(#[SensitiveParameter] array $options): static
    {
        // @phpstan-ignore new.static (users extend Client; a subclass keeps the constructor or overrides this)
        return new static($this->transporter->withOptions($options));
    }

    /**
     * What this client sends with every request (the base URI, the API version, the betas, the workspace, the retries
     * and the timeouts of a Guzzle client the factory built), never its key or token: for a diagnostic page or
     * command that shows what's in use.
     */
    public function settings(): ClientSettings
    {
        return $this->transporter->settings();
    }

    /**
     * Sends a request to any API path, for an endpoint the client has no method for yet: the parameters go in the
     * query for GET and DELETE and in a JSON body for POST and PUT. An error status throws as on every other method.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function request(string $method, string $path, array $parameters = []): RawResponse
    {
        return (new Raw($this->transporter))->request($method, $path, $parameters);
    }
}
