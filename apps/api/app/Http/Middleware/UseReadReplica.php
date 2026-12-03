<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reports, dashboards and the admin lists read from the read replica
 * (audit G-81), so a heavy report cannot slow checkout or dispatch on the
 * main database.
 *
 * Only on routes that read and never write. While the route runs, the
 * default connection is pgsql_read; sign-in has already been checked on the
 * main database, and the default goes back afterwards. Without DB_READ_HOST
 * nothing changes: these routes read the main database as before.
 *
 * A replica can be a second or two behind. That is fine for a report or a
 * list; it is why live screens (the kitchen board, the driver's delivery,
 * live driver positions) do not use this.
 */
final class UseReadReplica
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::configured() || ! $request->isMethodSafe()) {
            return $next($request);
        }

        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_read');

        try {
            return $next($request);
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    public static function configured(): bool
    {
        return filled(config('database.connections.pgsql_read.host'));
    }
}
