<?php

declare(strict_types=1);

namespace Anthropic\Responses\Organization;

/**
 * What a federation rule's tokens act as: today always `type` `service_account`, with its `serviceAccountId` and the
 * `serviceAccountName` it had when the rule was read. Check `type` first, as the reference asks: another target type
 * may carry neither ID, and both are null then.
 */
class FederationRuleTarget
{
    /**
     * @param  array{type: string, service_account_id?: string, service_account_name?: string|null}  $attributes
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $serviceAccountId,
        public readonly ?string $serviceAccountName,
        protected readonly array $attributes,
    ) {}

    /**
     * @param  array{type: string, service_account_id?: string, service_account_name?: string|null}  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            $attributes['type'],
            $attributes['service_account_id'] ?? null,
            $attributes['service_account_name'] ?? null,
            $attributes,
        );
    }

    /**
     * @return array{type: string, service_account_id?: string, service_account_name?: string|null}
     */
    public function toArray(): array
    {
        $result = ['type' => $this->type];

        // each only when the API sent it: a null it sent stays as it came
        if ($this->serviceAccountId !== null) {
            $result['service_account_id'] = $this->serviceAccountId;
        }

        if ($this->serviceAccountName !== null) {
            $result['service_account_name'] = $this->serviceAccountName;
        }

        return array_replace($this->attributes, $result);
    }
}
