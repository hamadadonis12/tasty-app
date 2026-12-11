<?php

declare(strict_types=1);

namespace App\Support\Tracing;

use Illuminate\Log\Context\Repository;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\TraceId;

use function Sentry\configureScope;

/**
 * The request id and W3C trace context of the work in hand (audits G-73, G-23).
 *
 * A request gets one id. It is the X-Request-Id the caller sent, when that
 * looks like an id, or a new one. A W3C traceparent header joins the
 * caller's trace; without one, a new trace starts here.
 *
 * Stored in Laravel's Context, so:
 * - every log line written while the work runs carries request_id and
 *   trace_id;
 * - a job queued from the request carries both to the worker, which logs
 *   them too (Context travels inside the job's payload);
 * - Kafka messages are given the same values as headers (headers()), so the
 *   Push Notification Service and any later consumer log them;
 * - Sentry reports are tagged with them.
 */
final class Trace
{
    public const REQUEST_ID = 'request_id';

    public const TRACE_ID = 'trace_id';

    /** Hidden: travels with jobs, never written to a log line. */
    private const PARENT = 'traceparent';

    /** The Kafka header names (lower case, as HTTP/2 and W3C write them). */
    public const HEADER_REQUEST_ID = 'x-request-id';

    public const HEADER_TRACEPARENT = 'traceparent';

    /** What a caller's request id may look like (log and header safety). */
    private const REQUEST_ID_PATTERN = '/^[A-Za-z0-9-]{1,64}$/';

    private const TRACEPARENT_PATTERN = '/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/';

    /**
     * Starts the trace for one piece of work: an API request, a consumed
     * Kafka message, a command. Anything a caller offered that does not look
     * right is replaced, never trusted as-is.
     */
    public static function begin(?string $requestId = null, ?string $traceparent = null): string
    {
        $requestId = is_string($requestId) && preg_match(self::REQUEST_ID_PATTERN, $requestId) === 1
            ? $requestId
            : (string) Str::uuid();

        $callerTraceId = self::traceIdOf($traceparent);
        $flags = self::flagsOf($traceparent) ?? '01';
        [$traceId, $spanId] = self::joinSentry($callerTraceId, $callerTraceId === null ? null : substr(strtolower(trim((string) $traceparent)), 36, 16));

        Context::add(self::REQUEST_ID, $requestId);
        Context::add(self::TRACE_ID, $traceId);
        // This hop's own span, a child of the caller's when there was one.
        Context::addHidden(self::PARENT, "00-{$traceId}-{$spanId}-{$flags}");

        self::tagErrorReports();

        return $requestId;
    }

    /** Joins the trace a consumed message carries (its Kafka headers). */
    public static function fromHeaders(array $headers): string
    {
        $headers = array_change_key_case($headers, CASE_LOWER);

        return self::begin(
            isset($headers[self::HEADER_REQUEST_ID]) ? (string) $headers[self::HEADER_REQUEST_ID] : null,
            isset($headers[self::HEADER_TRACEPARENT]) ? (string) $headers[self::HEADER_TRACEPARENT] : null,
        );
    }

    public static function requestId(): ?string
    {
        $id = Context::get(self::REQUEST_ID);

        return is_string($id) ? $id : null;
    }

    public static function traceparent(): ?string
    {
        $parent = Context::getHidden(self::PARENT);

        return is_string($parent) ? $parent : null;
    }

    /**
     * The headers to put on a Kafka message written now. Empty outside any
     * traced work (a scheduled command), which consumers accept.
     *
     * @return array<string, string>
     */
    public static function headers(): array
    {
        return array_filter([
            self::HEADER_REQUEST_ID => self::requestId(),
            self::HEADER_TRACEPARENT => self::traceparent(),
        ], fn (?string $v): bool => $v !== null && $v !== '');
    }

    /** Forgets the trace, between two messages a consumer handles. */
    public static function end(): void
    {
        Context::forget([self::REQUEST_ID, self::TRACE_ID]);
        Context::forgetHidden(self::PARENT);
    }

    /**
     * Sentry tags for whatever is reported while this work runs. A no-op
     * without SENTRY_LARAVEL_DSN.
     */
    public static function tagErrorReports(): void
    {
        $requestId = self::requestId();
        $traceId = Context::get(self::TRACE_ID);

        configureScope(function (Scope $scope) use ($requestId, $traceId): void {
            if ($requestId !== null) {
                $scope->setTag(self::REQUEST_ID, $requestId);
            }
            if (is_string($traceId)) {
                $scope->setTag(self::TRACE_ID, $traceId);
            }
        });
    }

    /**
     * Called when a queued job restores its Context in the worker, so its
     * error reports carry the request's id as well as its log lines.
     */
    public static function restored(Repository $context): void
    {
        if ($context->has(self::REQUEST_ID)) {
            self::tagErrorReports();
        }
    }

    /**
     * One trace in Sentry and in the logs (tracker G-73).
     *
     * With performance tracing on (SENTRY_TRACES_SAMPLE_RATE above 0),
     * Sentry has already started a transaction for this request when this
     * runs. It only continues Sentry's own "sentry-trace" header, so a W3C
     * traceparent from a portal is applied to it here: the transaction joins
     * the caller's trace, and this hop's span id is the transaction's, so
     * the push service's step that follows hangs under it. Without a caller's
     * trace, the logs take Sentry's trace id instead of inventing a second.
     * Tracing off (no transaction): fresh ids, as before.
     *
     * @return array{0: string, 1: string} trace id, this hop's span id
     */
    private static function joinSentry(?string $callerTraceId, ?string $callerSpanId): array
    {
        $transaction = SentrySdk::getCurrentHub()->getTransaction();

        if ($transaction === null) {
            return [$callerTraceId ?? bin2hex(random_bytes(16)), bin2hex(random_bytes(8))];
        }

        if ($callerTraceId !== null && $callerSpanId !== null) {
            $transaction->setTraceId(new TraceId($callerTraceId));
            $transaction->setParentSpanId(new SpanId($callerSpanId));
        }

        return [(string) $transaction->getTraceId(), (string) $transaction->getSpanId()];
    }

    private static function traceIdOf(?string $traceparent): ?string
    {
        if ($traceparent === null || preg_match(self::TRACEPARENT_PATTERN, strtolower(trim($traceparent)), $m) !== 1) {
            return null;
        }

        // All zeros is invalid by the W3C rules.
        return $m[1] === str_repeat('0', 32) || $m[2] === str_repeat('0', 16) ? null : $m[1];
    }

    private static function flagsOf(?string $traceparent): ?string
    {
        if (self::traceIdOf($traceparent) === null) {
            return null;
        }

        return substr(strtolower(trim((string) $traceparent)), -2);
    }
}
