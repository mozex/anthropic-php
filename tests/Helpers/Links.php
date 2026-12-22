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

/**
 * Moves a directory away and leaves a link to another in its place, as another process would: PHP's own `rename()` would
 * clear the paths this process has resolved.
 */
function swapForLink(string $directory, string $target): bool
{
    $command = PHP_OS_FAMILY === 'Windows' ? 'move "'.$directory.'" "'.$directory.'-moved" >NUL 2>&1' : 'mv '.escapeshellarg($directory).' '.escapeshellarg($directory.'-moved');
    exec($command, $output, $code);

    return $code === 0 && memoryLink($target, $directory);
}

/**
 * Removes links, never what they lead to: a junction goes with `rmdir()`, a symlink with `unlink()`, and each warns on
 * the other's.
 */
function removeLinks(string ...$links): void
{
    set_error_handler(fn (): bool => true);

    foreach ($links as $link) {
        PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
    }

    restore_error_handler();
}
