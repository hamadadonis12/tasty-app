<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * A TCP port nobody is listening on, for a test that starts its own server
 * (tracker G-165).
 *
 * The concurrency tests used fixed ports (8129, 8131); when anything else
 * held one - another job on the same CI runner, a second test run - the
 * server could not start and the test skipped itself, so the one check that
 * proves two requests at once are safe silently stopped running. The system
 * hands out a free port instead.
 */
final class FreePort
{
    public static function pick(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $code, $message);

        if ($socket === false) {
            throw new RuntimeException("No free local port: {$message} ({$code})");
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) strrchr($name, ':'), 1);
    }
}
