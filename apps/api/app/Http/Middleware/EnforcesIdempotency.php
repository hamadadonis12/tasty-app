<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
                'Idempotency-Key' => [__('Send an Idempotency-Key header so this request is safe to retry.')],
            ]);
        }

        if ($key === null || $key === '' || $user === null) {
            return $next($request);
        }

        if (mb_strlen($key) > 191) {
            return ApiResponse::error(ErrorCode::ValidationFailed, [
                'Idempotency-Key' => [__('That key is too long.')],
            ]);
        }

        $hash = hash('sha256', $request->getMethod().'|'.$request->path().'|'.$this->canonicalBody($request));

        $existing = IdempotencyKey::where('key', $key)->where('user_id', $user->id)->first();

        if ($existing !== null) {
            return $this->answerFor($existing, $hash, $request, $next);
        }

        try {
            $record = IdempotencyKey::create([
                'key' => $key,
                'user_id' => $user->id,
                'endpoint' => $request->path(),
                'request_hash' => $hash,
            ]);
        } catch (QueryException $e) {
            /*
             * Another request holding this key won the insert.
             *
             * The record has to be re-read and its hash compared, exactly as
             * it would have been a microsecond earlier. Simply proceeding
             * would mean two simultaneous requests sending the same key with
             * different carts both pass - and whichever lost would be handed
             * the other one's order as though it were its own. The check above
             * cannot catch that: neither request had written anything when
             * both read.
             */
            if (($e->errorInfo[0] ?? null) !== '23505') {
                throw $e;
            }

            $winner = IdempotencyKey::where('key', $key)->where('user_id', $user->id)->first();

            if ($winner === null) {
                // The winner rolled back between the conflict and this read,
                // so nothing holds the key any more. Treat it as a first
                // attempt rather than inventing a conflict.
                return $next($request);
            }

            return $this->answerFor($winner, $hash, $request, $next);
        }

        return $this->run($record, $request, $next);
    }

    /**
     * Run the request for the key this request holds, and keep its answer.
     */
    private function run(IdempotencyKey $record, Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Only successful responses are replayable. Storing a failure would
        // pin a transient error - a stale location, a lost race - to the key
        // forever, so a legitimate retry could never succeed.
        if ($response->getStatusCode() < 400) {
            $body = json_decode($response->getContent(), true);

            /*
             * Secrets shown once (a partner API key, a webhook signing
             * secret, tracker G-126) are never kept for a replay: the
             * controller names them, and a replayed answer comes without
             * them rather than storing them in clear.
             */
            foreach ((array) $request->attributes->get('idempotency_redact', []) as $path) {
                if (is_array($body)) {
                    Arr::forget($body, (string) $path);
                }
            }

            $record->forceFill([
                'response_status' => $response->getStatusCode(),
                'response_body' => $body,
                'completed_at' => now(),
            ])->save();
        } else {
            $record->delete();
        }

        return $response;
    }

    /**
     * Take over a key whose request died (a killed worker, a deploy).
     *
     * Claimed with one conditional update, so of several retries arriving
     * together exactly one runs the write (review F5). The claim restarts the
     * key's clock, so the others now see a request in progress and wait for
     * its answer. Before, every retry ran the write itself and none stored
     * its answer, so the key stayed stuck and each later retry ran it again.
     *
     * @phpstan-impure
     */
    private function claimAbandoned(IdempotencyKey $record): bool
    {
        $before = now()->subSeconds((int) config('idempotency.abandoned_after_seconds', 120));

        return IdempotencyKey::query()
            ->whereKey($record->getKey())
            ->whereNull('completed_at')
            ->where('created_at', '<', $before)
            ->update(['created_at' => now()]) === 1;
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
        // A form with a picture (a new promoted banner): the browser picks a new
        // separator line on every send, so the raw bytes of a retry never match.
        // Its fields and the files' contents are compared instead.
        if (str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'multipart/form-data')) {
            $files = [];
            foreach ($request->allFiles() as $name => $file) {
                foreach (is_array($file) ? $file : [$file] as $i => $one) {
                    $path = $one->getRealPath();
                    $files["{$name}.{$i}"] = $path === false ? '' : (string) hash_file('sha256', $path);
                }
            }
            $fields = $request->request->all();
            ksort($fields);
            ksort($files);

            return json_encode(['fields' => $fields, 'files' => $files], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        }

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

    /**
     * What to do about a key somebody else already holds.
     *
     * The same decision whether the record was found by the read before the
     * insert or by the read after losing the insert - and it has to be, or the
     * two paths disagree about what a reused key means depending on timing.
     */
    private function answerFor(IdempotencyKey $record, string $hash, Request $request, Closure $next): Response
    {
        /*
         * Same key, different request. That is a client bug, not a retry -
         * serving the earlier response would silently discard whatever the
         * caller actually asked for this time.
         */
        if ($record->request_hash !== $hash) {
            $refused = ApiResponse::error(ErrorCode::IdempotencyKeyReused);

            // Says the other request was still running when this one came.
            if ($record->completed_at === null) {
                $refused->headers->set('Idempotent-In-Flight', 'true');
            }

            return $refused;
        }

        if ($record->completed_at !== null) {
            return response()->json(
                $record->response_body,
                $record->response_status ?? 200
            )->header('Idempotent-Replay', 'true');
        }

        /*
         * Recorded but not finished: the first attempt is still running.
         *
         * Letting the second one through ran the same write twice at once
         * (audit G-147) - two payment prompts on one phone for one order. So
         * the second waits for the first and is handed its answer, which is
         * what a retry of a slow request wants. If the first fails it frees
         * the key and this one runs instead; if it is still busy after the
         * wait, the caller is told to try again rather than run it twice.
         */
        // A request that died long ago is not worth waiting for.
        if ($this->claimAbandoned($record)) {
            return $this->run($record, $request, $next);
        }

        $deadline = microtime(true) + (float) config('idempotency.wait_seconds', 8);

        while (microtime(true) < $deadline) {
            usleep(100_000);

            $fresh = IdempotencyKey::query()->whereKey($record->getKey())->first();

            if ($fresh === null) {
                // The first attempt failed and released the key.
                return $this->handle($request, $next);
            }

            if ($fresh->completed_at !== null) {
                // Says it waited on a request running alongside it.
                $answer = $this->answerFor($fresh, $hash, $request, $next);
                $answer->headers->set('Idempotent-Waited', 'true');

                return $answer;
            }
        }

        /*
         * A record this old with no answer belongs to a request that died
         * (a killed worker, a deploy). This one takes over - if it is the
         * one that claims it - rather than leaving the key stuck.
         */
        if ($this->claimAbandoned($record)) {
            return $this->run($record, $request, $next);
        }

        return ApiResponse::error(ErrorCode::RequestInProgress)->header('Retry-After', '2');
    }
}
