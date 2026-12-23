<?php

declare(strict_types=1);

namespace Anthropic\Credentials;

use Anthropic\Exceptions\UnsafeFileException;

/**
 * Reads a profile's files. On Linux and macOS a config others can change (its `base_url` decides where the refresh and
 * identity tokens go) and a credentials file others can read are refused, as the official SDK refuses them; Windows has
 * neither these owners nor these modes.
 *
 * @internal
 */
class ProfileFile
{
    /**
     * The permission bits a config can't have: written by its group or by others.
     */
    private const CONFIG = 0022;

    /**
     * The permission bits a credentials file can't have: anything for its group or for others.
     */
    private const SECRET = 0077;

    /**
     * The JSON object in a config file, or an empty array when it's missing or isn't one.
     *
     * @return array<array-key, mixed>
     */
    public static function config(string $path): array
    {
        return self::decoded(self::configText($path));
    }

    /**
     * A config file's text, empty when it's missing or can't be read.
     */
    public static function configText(string $path): string
    {
        return self::read($path, self::CONFIG, 'chmod go-w');
    }

    /**
     * The JSON object in a credentials file, or an empty array when it's missing or isn't one.
     *
     * @return array<array-key, mixed>
     */
    public static function secret(string $path): array
    {
        return self::decoded(self::read($path, self::SECRET, 'chmod 600'));
    }

    /**
     * Why a file with this owner and mode is refused, or null when it isn't: it belongs to this process's user or to
     * root (any owner will do when this process is root), and has none of the forbidden bits.
     *
     * @param  int|null  $user  this process's user, null when there's no telling
     */
    public static function refusal(int $owner, int $mode, int $forbidden, ?int $user, string $fix): ?string
    {
        $owned = $user === null || $user === 0 || in_array($owner, [$user, 0], true);

        if ($owned && ($mode & $forbidden) === 0) {
            return null;
        }

        // only its owner can change a file's mode: one mounted into a container is changed outside it, or copied in
        $fix = match (true) {
            ! $owned => "chown {$user}",
            $owner === 0 && $user !== 0 => "{$fix} as root, or copy it to a file of this user's own:",
            default => $fix,
        };

        return sprintf('it belongs to user %d with mode %04o, where it has to belong to this process\'s user%s or to root, with none of the bits %04o. Fix: %s', $owner, $mode & 0777, $user === null ? '' : " ({$user})", $forbidden, $fix);
    }

    private static function read(string $path, int $forbidden, string $fix): string
    {
        // a missing file is the usual case (no profile), so it's looked for rather than opened and warned about
        $file = is_file($path) ? @fopen($path, 'rb') : false;

        if ($file === false) {
            return '';
        }

        try {
            $refusal = self::refused($file, $forbidden, $fix);

            if ($refusal !== null) {
                throw new UnsafeFileException("The profile file {$path} is refused: {$refusal} {$path}");
            }

            return (string) stream_get_contents($file);
        } finally {
            fclose($file);
        }
    }

    /**
     * The open file judged, so it's the one that's then read.
     *
     * @param  resource  $file
     */
    private static function refused(mixed $file, int $forbidden, string $fix): ?string
    {
        $stat = DIRECTORY_SEPARATOR === '\\' ? false : fstat($file);

        return $stat === false ? null : self::refusal($stat['uid'], $stat['mode'], $forbidden, self::user(), $fix);
    }

    /**
     * The user this process runs as: a file it makes belongs to them, where the posix extension is missing.
     */
    private static function user(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        $probe = @tmpfile();
        $stat = $probe === false ? false : fstat($probe);

        return $stat === false ? null : $stat['uid'];
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decoded(string $contents): array
    {
        $data = json_decode($contents, true);

        return is_array($data) ? $data : [];
    }
}
