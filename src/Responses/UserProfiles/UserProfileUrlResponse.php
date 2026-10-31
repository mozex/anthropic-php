<?php

declare(strict_types=1);

namespace Anthropic\Responses\UserProfiles;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\UserProfiles\Fakeable;

/**
 * A URL for the person a user profile represents: an action URL (`type` `user_profile_action_url`) or the beta's
 * enrollment URL (`enrollment_url`), open to anyone holding it until `expiresAt`.
 *
 * @implements ResponseContract<array{type: string, url: string, expires_at: string}>
 */
class UserProfileUrlResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, url: string, expires_at: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, url: string, expires_at: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $url,
        public readonly string $expiresAt,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, url: string, expires_at: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['url'],
            $attributes['expires_at'],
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
            'type' => $this->type,
            'url' => $this->url,
            'expires_at' => $this->expiresAt,
        ]);
    }
}
