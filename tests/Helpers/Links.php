<?php

declare(strict_types=1);

/**
 * Links a directory: a junction on Windows, which needs no administrator, a symlink elsewhere.
 */
function memoryLink(string $target, string $link): bool
{
    if (PHP_OS_FAMILY === 'Windows') {
        exec('cmd /c mklink /J "'.$link.'" "'.$target.'" 2>NUL', $output, $code);

        return $code === 0;
    }

    return @symlink($target, $link);
}
