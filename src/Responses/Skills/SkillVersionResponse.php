<?php

declare(strict_types=1);

namespace Anthropic\Responses\Skills;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Skills\Fakeable;

/**
 * A skill version: `name` is the skill's slug (its `SKILL.md` `name`), `description` its `SKILL.md` description.
 *
 * @implements ResponseContract<array{id: string, type: string, skill_id: string, name: string, description: string, created_at: string}>
 */
class SkillVersionResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{id: string, type: string, skill_id: string, name: string, description: string, created_at: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{id: string, type: string, skill_id: string, name: string, description: string, created_at: string}  $attributes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $skillId,
        public readonly string $name,
        public readonly string $description,
        public readonly string $createdAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{id: string, type: string, skill_id: string, name: string, description: string, created_at: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['id'],
            $attributes['type'],
            $attributes['skill_id'],
            $attributes['name'],
            $attributes['description'],
            $attributes['created_at'],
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
            'skill_id' => $this->skillId,
            'name' => $this->name,
            'description' => $this->description,
            'created_at' => $this->createdAt,
        ]);
    }
}
