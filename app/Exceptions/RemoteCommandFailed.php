<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A command reached the server and failed there: its exit code is not the one of a failed SSH
 * connection (255). Running it again would repeat its effects, so it is never retried as an SSH
 * failure, even when its output mentions one (a `git clone` that failed on a submodule's host
 * key prints "Host key verification failed").
 */
class RemoteCommandFailed extends RuntimeException
{
    /** Exit code of ssh when the connection, not the command, failed. */
    public const SSH_FAILURE = 255;

    public static function unlessSshFailed(string $message, ?int $exitCode): ?self
    {
        if ($exitCode === null || $exitCode === 0 || $exitCode === self::SSH_FAILURE) {
            return null;
        }

        return new self($message, $exitCode);
    }
}
