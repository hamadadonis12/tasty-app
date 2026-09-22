<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request an id that appears in both the response envelope and the
 * log line, so a user-visible failure can be traced without the response ever
 * carrying internal detail.
 */
final class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->header('X-Request-Id') ?: (string) Str::uuid();
        $request->attributes->set('request_id', $id);

        return tap($next($request), fn (Response $r) => $r->headers->set('X-Request-Id', $id));
    }
}
