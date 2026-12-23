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
 * clear the paths this process has resolved, and its `symlink()` would write where one of them led.
 */
function swapForLink(string $directory, string $target): bool
{
    if (PHP_OS_FAMILY === 'Windows') {
        exec('move "'.$directory.'" "'.$directory.'-moved" >NUL 2>&1', $output, $code);

        return $code === 0 && memoryLink($target, $directory);
    }

    exec('mv '.escapeshellarg($directory).' '.escapeshellarg($directory.'-moved').' && ln -s '.escapeshellarg($target).' '.escapeshellarg($directory), $output, $code);

    return $code === 0;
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
