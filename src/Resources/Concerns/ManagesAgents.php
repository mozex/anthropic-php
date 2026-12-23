<?php

declare(strict_types=1);

namespace Anthropic\Resources\Concerns;

use Anthropic\Schema\EmptyObjects;
use ArrayObject;

/**
 * What the Managed Agents resources share: their beta, and `{}` for the maps PHP can only write as `[]`.
 */
trait ManagesAgents
{
    /**
     * The beta every Managed Agents endpoint is documented under.
     */
    private const MANAGED_AGENTS_BETA = 'managed-agents-2026-04-01';

    /**
     * The parameters with an object where the API refuses the list that decoded JSON and a literal `[]` encode as:
     * `metadata`, an environment's `config.packages`, and the empty maps inside each custom tool's schema, a session's
     * `agent.tools` too. So an agent read from the API can be changed and sent back.
     *
     * @param  array<array-key, mixed>  $parameters
     * @return array<string, mixed>
     */
    private static function withObjects(array $parameters): array
    {
        if (is_array($parameters['metadata'] ?? null)) {
            $parameters['metadata'] = self::map($parameters['metadata']);
        }

        if (is_array($parameters['tools'] ?? null)) {
            $parameters['tools'] = array_map(EmptyObjects::anyDefinition(...), $parameters['tools']);
        }

        if (is_array($parameters['agent'] ?? null)) {
            $parameters['agent'] = self::withObjects($parameters['agent']);
        }

        if (is_array($parameters['config'] ?? null) && is_array($parameters['config']['packages'] ?? null)) {
            $parameters['config']['packages'] = self::map($parameters['config']['packages']);
        }

        /** @var array<string, mixed> $parameters */
        return $parameters;
    }

    /**
     * An array that would encode as a list, as an object.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>|ArrayObject<array-key, mixed>
     */
    private static function map(array $value): array|ArrayObject
    {
        return array_is_list($value) ? new ArrayObject($value) : $value;
    }
}
