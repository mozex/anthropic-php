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
 * A page of a session's history: `nextPage` is the next one's `page`, null on the last.
 *
 * @phpstan-import-type SessionEventShape from SessionEvent
 *
 * @phpstan-type SessionEventListShape array{data: array<int, SessionEventShape>, next_page?: string|null}
 *
 * @implements ResponseContract<SessionEventListShape>
 */
class SessionEventListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<SessionEventListShape>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, SessionEvent>  $data
     * @param  SessionEventListShape  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $nextPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  SessionEventListShape  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(SessionEvent::from(...), $attributes['data']),
            $attributes['next_page'] ?? null,
            $meta,
            $attributes,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function toArray(): array
    {
        $result = [
            'data' => array_map(static fn (SessionEvent $event): array => $event->toArray(), $this->data),
        ];

        // only when the API sent it: a null it sent stays as it came
        if ($this->nextPage !== null) {
            $result['next_page'] = $this->nextPage;
        }

        return array_replace($this->attributes, $result);
    }
}
