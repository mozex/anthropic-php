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
 * A page of sessions: `nextPage` and `prevPage` are the `page` of the ones after and before it, null when there's none.
 *
 * @phpstan-import-type SessionShape from SessionResponse
 *
 * @phpstan-type SessionListShape array{data: array<int, SessionShape>, next_page?: string|null, prev_page?: string|null}
 *
 * @implements ResponseContract<SessionListShape>
 */
class SessionListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<SessionListShape>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, SessionResponse>  $data
     * @param  SessionListShape  $attributes
     */
    private function __construct(
        public readonly array $data,
        public readonly ?string $nextPage,
        public readonly ?string $prevPage,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  SessionListShape  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $item): SessionResponse => SessionResponse::from($item, $meta), $attributes['data']),
            $attributes['next_page'] ?? null,
            $attributes['prev_page'] ?? null,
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
            'data' => array_map(static fn (SessionResponse $item): array => $item->toArray(), $this->data),
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->nextPage !== null) {
            $result['next_page'] = $this->nextPage;
        }

        if ($this->prevPage !== null) {
            $result['prev_page'] = $this->prevPage;
        }

        return array_replace($this->attributes, $result);
    }
}
