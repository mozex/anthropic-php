<?php

declare(strict_types=1);

namespace Anthropic\Resources\Concerns;

trait UploadsSkillFiles
{
    /**
     * The parameters with `files` as a list, so even one zip archive goes out as a `files[]` part, the name the API
     * reads.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private static function withFileList(array $parameters): array
    {
        if (array_key_exists('files', $parameters) && ! is_array($parameters['files'])) {
            $parameters['files'] = [$parameters['files']];
        }

        return $parameters;
    }
}
