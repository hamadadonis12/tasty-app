<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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
        /*
         * A caller's id is kept only if it looks like one.
         *
         * Accepted as-is, it went straight into log lines and response
         * headers - a place to smuggle newlines into logs, or kilobytes of
         * text into every line written for that request.
         */
        $offered = (string) $request->header('X-Request-Id', '');

        $id = preg_match('/^[A-Za-z0-9-]{1,64}$/', $offered) === 1
            ? $offered
            : (string) Str::uuid();
        $request->attributes->set('request_id', $id);

        /*
         * Every log line written while handling this request carries its id.
         *
         * Before, only the unhandled-exception line did - so a warning about
         * a failed realtime push, or an audit write, could not be tied back to
         * the request a user reported.
         */
        Log::shareContext(['request_id' => $id]);

        return tap($next($request), fn (Response $r) => $r->headers->set('X-Request-Id', $id));
    }
}
