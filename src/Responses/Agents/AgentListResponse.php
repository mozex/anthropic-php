<?php

declare(strict_types=1);

namespace Anthropic\Responses\Agents;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Agents\Fakeable;

/**
 * A page of agents, or of one agent's versions: `nextPage` is the next one's `page`, null on the last.
 *
 * @phpstan-import-type AgentShape from AgentResponse
 *
 * @phpstan-type AgentListShape array{data: array<int, AgentShape>, next_page?: string|null}
 *
 * @implements ResponseContract<AgentListShape>
 */
class AgentListResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<AgentListShape>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array<int, AgentResponse>  $data
     * @param  AgentListShape  $attributes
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
     * @param  AgentListShape  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            array_map(fn (array $item): AgentResponse => AgentResponse::from($item, $meta), $attributes['data']),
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
            'data' => array_map(static fn (AgentResponse $item): array => $item->toArray(), $this->data),
        ];

        // each only when the API sent it: a null or an empty list it sent stays as it came
        if ($this->nextPage !== null) {
            $result['next_page'] = $this->nextPage;
        }

        return array_replace($this->attributes, $result);
    }
}
