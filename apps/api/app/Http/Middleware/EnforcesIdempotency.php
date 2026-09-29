<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a write safe to retry.
 *
 * A driver on a failing connection taps Accept, the response never arrives,
 * the app retries. Without this, the retry is a second request: a second
 * delivery, a second stage event, a second payment. With it, the retry
 * receives the original response.
 *
 * Scoped per user, because two drivers may legitimately generate the same key
 * and one must never receive the other's response.
 */
final class EnforcesIdempotency
{
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $key = $request->header('Idempotency-Key');
        $user = $request->user();

        /*
         * Optional unless the route says otherwise.
         *
         * Most writes are safe to retry without one. Order creation is not -
         * a second POST with no key is a second order - so those routes are
         * declared `idempotency:required` and refuse a request that arrives
         * without one, rather than quietly accepting a duplicate.
         */
        if (($key === null || $key === '') && $mode === 'required') {
            return ApiResponse::error(ErrorCode::ValidationFailed, [
                'Idempotency-Key' => ['Send an Idempotency-Key header so this request is safe to retry.'],
            ]);
        }

        if ($key === null || $key === '' || $user === null) {
            return $next($request);
        }

        if (mb_strlen($key) > 191) {
            return ApiResponse::error(ErrorCode::ValidationFailed, [
                'Idempotency-Key' => ['That key is too long.'],
            ]);
        }

        $hash = hash('sha256', $request->getMethod().'|'.$request->path().'|'.$this->canonicalBody($request));

        $existing = IdempotencyKey::where('key', $key)->where('user_id', $user->id)->first();

        if ($existing !== null) {
            /*
             * Same key, different body. That is a client bug, not a retry -
             * serving the earlier response would silently discard whatever the
             * caller actually asked for this time.
             */
            if ($existing->request_hash !== $hash) {
                return ApiResponse::error(ErrorCode::IdempotencyKeyReused);
            }

            if ($existing->completed_at !== null) {
                return response()->json(
                    $existing->response_body,
                    $existing->response_status ?? 200
                )->header('Idempotent-Replay', 'true');
            }

            /*
             * Recorded but never completed: the first attempt is still in
             * flight, or it died. Let this one through rather than blocking -
             * the domain services are individually idempotent, so a duplicate
             * is absorbed there.
             */
            return $next($request);
        }

        try {
            $record = IdempotencyKey::create([
                'key' => $key,
                'user_id' => $user->id,
                'endpoint' => $request->path(),
                'request_hash' => $hash,
            ]);
        } catch (QueryException $e) {
            // Two retries arrived at once and the other won the insert. Let
            // this one proceed; the domain absorbs the duplicate.
            if (($e->errorInfo[0] ?? null) === '23505') {
                return $next($request);
            }

            throw $e;
        }

        $response = $next($request);

        // Only successful responses are replayable. Storing a failure would
        // pin a transient error - a stale location, a lost race - to the key
        // forever, so a legitimate retry could never succeed.
        if ($response->getStatusCode() < 400) {
            $record->forceFill([
                'response_status' => $response->getStatusCode(),
                'response_body' => json_decode($response->getContent(), true),
                'completed_at' => now(),
            ])->save();
        } else {
            $record->delete();
        }

        return $response;
    }

    /**
     * A fingerprint of what was asked for, not of how it was typed.
     *
     * Two retries of the same request can differ byte for byte - a re-encoded
     * body, keys in a different order, different whitespace - and hashing the
     * raw bytes would call those a conflict and refuse a legitimate retry with
     * a 409. Sorting the decoded structure compares the request instead of its
     * spelling. A body that is not JSON is hashed as it arrived.
     */
    private function canonicalBody(Request $request): string
    {
        $raw = $request->getContent();

        if ($raw === '') {
            return '';
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return $raw;
        }

        $sort = function (array $value) use (&$sort): array {
            // Lists keep their order: [a, b] and [b, a] are different carts.
            if (! array_is_list($value)) {
                ksort($value);
            }

            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $sort($item);
                }
            }

            return $value;
        };

        return json_encode($sort($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: $raw;
    }
}
