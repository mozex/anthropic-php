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
 * The events a session took, in the order sent, each with the ID it goes by in the history and on the stream.
 *
 * @phpstan-import-type SessionEventShape from SessionEvent
 *
 * @phpstan-type SentSessionEventsShape array{data?: array<int, SessionEventShape>}
 *
 * @implements ResponseContract<SentSessionEventsShape>
 */
class SentSessionEventsResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<SentSessionEventsShape>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, SessionEvent>  $data
     * @param  SentSessionEventsShape  $attributes
     */
    private function __construct(
        public readonly array $data,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  SentSessionEventsShape  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(SessionEvent::from(...), $attributes['data'] ?? []),
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        // the reference has it optional
        if ($this->data === []) {
            return $this->attributes;
        }

        return array_replace($this->attributes, [
            'data' => array_map(static fn (SessionEvent $event): array => $event->toArray(), $this->data),
        ]);
    }
}
