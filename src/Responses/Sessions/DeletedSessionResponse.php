<?php

declare(strict_types=1);

namespace Anthropic\Responses\Sessions;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Sessions\Fakeable;

/**
 * A deleted session, its ID in `$sessionId` and `$id`: either is read from the other when an answer has one of them
 * only.
 *
 * @implements ResponseContract<array{id: string, type: string, session_id?: string}>
 */
class DeletedSessionResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, session_id?: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id?: string, type: string, session_id?: string}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $sessionId,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id?: string, type: string, session_id?: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'] ?? $attributes['session_id'] ?? '',
            $attributes['type'],
            $attributes['session_id'] ?? $attributes['id'] ?? '',
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        return array_replace($this->attributes, [
            'id' => $this->id,
            'type' => $this->type,
        ]);
    }
}
