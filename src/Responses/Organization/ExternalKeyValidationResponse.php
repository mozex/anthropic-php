<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

use Anthropic\Contracts\ResponseContract;
use Anthropic\Contracts\ResponseHasMetaInformationContract;
use Anthropic\Responses\Concerns\ArrayAccessible;
use Anthropic\Responses\Concerns\HasMetaInformation;
use Anthropic\Responses\Meta\MetaInformation;
use Anthropic\Testing\Responses\Concerns\Organization\Fakeable;

/**
 * The result of validating an external key, `type` `external_key_validation`: `status` `success` when the encrypt and
 * decrypt round trip against the KMS key worked, or `failure` when it failed or timed out, with the reason in `error`
 * (null otherwise, and re-serialized only when not null, so a null the API sent stays as it came).
 *
 * @implements ResponseContract<array{type: string, error?: string|null, status: string}>
 */
class ExternalKeyValidationResponse implements ResponseContract, ResponseHasMetaInformationContract
{
    /**
     * @use ArrayAccessible<array{type: string, error?: string|null, status: string}>
     */
    use ArrayAccessible;

    use Fakeable;
    use HasMetaInformation;

    /**
     * @param  array{type: string, error?: string|null, status: string}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly string $status,
        public readonly ?string $error,
        private readonly MetaInformation $meta,
        protected readonly array $attributes,
    ) {}

    /**
     * Acts as static factory, and returns a new Response instance.
     *
     * @param  array{type: string, error?: string|null, status: string}  $attributes
     */
    public static function from(array $attributes, MetaInformation $meta): self
    {
        return new self(
            $attributes['type'],
            $attributes['status'],
            $attributes['error'] ?? null,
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
            'type' => $this->type,
            'status' => $this->status,
        ];

        // only when the API sent it: a null it sent stays as it came
        if ($this->error !== null) {
            $result['error'] = $this->error;
        }

        return array_replace($this->attributes, $result);
    }
}
