<?php

declare(strict_types=1);

namespace Anthropic\Webhooks;

/**
 * A webhook event: `id` is the event's (the same as the `webhook-id` header, and every retry's, so deduplicate on it),
 * `createdAt` when the event happened (a retry is signed later), `data` what it's about, by ID only: fetch the resource
 * to see its state.
 */
class WebhookEvent
{
    /**
     * @param  array{type: string, id: string, created_at: string, data: array{type: string, id: string, organization_id?: string, workspace_id?: string, session_thread_id?: string, vault_id?: string, enforcement_action_id?: string}}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly string $createdAt,
        public readonly WebhookEventData $data,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, id: string, created_at: string, data: array{type: string, id: string, organization_id?: string, workspace_id?: string, session_thread_id?: string, vault_id?: string, enforcement_action_id?: string}}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['id'],
            $attributes['created_at'],
            WebhookEventData::from($attributes['data']),
            $attributes,
        );
    }

    /**
     * The event as it came, every key kept.
     *
     * @return array{type: string, id: string, created_at: string, data: array{type: string, id: string, organization_id?: string, workspace_id?: string, session_thread_id?: string, vault_id?: string, enforcement_action_id?: string}}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'type' => $this->type,
            'id' => $this->id,
            'created_at' => $this->createdAt,
            'data' => $this->data->toArray(),
        ]);
    }
}
