<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Tracing\Trace;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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
         * text into every line written for that request. The same goes for a
         * W3C traceparent: a valid one joins the caller's trace (audit G-73),
         * anything else starts a new one.
         */
        $id = Trace::begin(
            (string) $request->header('X-Request-Id', ''),
            (string) $request->header('traceparent', ''),
        );
        $request->attributes->set('request_id', $id);

        /*
         * Every log line written while handling this request carries its id.
         *
         * Before, only the unhandled-exception line did - so a warning about
         * a failed realtime push, or an audit write, could not be tied back to
         * the request a user reported. Trace::begin() puts it in Laravel's
         * Context too, which is what carries it into queued jobs, Kafka
         * message headers and Sentry reports.
         */
        Log::shareContext(['request_id' => $id]);

        return tap($next($request), fn (Response $r) => $r->headers->set('X-Request-Id', $id));
    }
}
