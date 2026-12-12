<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Models\PosConnection;
use App\Models\PosIdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a POS write safe to retry (docs/integrations/pos-api.md,
 * "Idempotency").
 *
 * The same rules as the rest of the API (EnforcesIdempotency), keyed by the
 * location instead of a person: a retry with the same Idempotency-Key and
 * the same request gets the first answer (`Idempotent-Replay: true`); the
 * same key with a different request is refused (IDEMPOTENCY_KEY_REUSED); a
 * retry while the first is still running is told to try again in a second
 * (REQUEST_IN_PROGRESS). Only successful answers are kept, for
 * `pos.api.idempotency_hours`.
 */
final class EnforcesPosIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('Idempotency-Key', '');
        $connection = $request->attributes->get('pos_connection');

        if ($key === '' || ! $connection instanceof PosConnection) {
            return $next($request);
        }

        if (mb_strlen($key) > 191) {
            return ApiResponse::error(ErrorCode::ValidationFailed, ['Idempotency-Key' => [__('That key is too long.')]]);
        }

        $hash = hash('sha256', $request->getMethod().'|'.$request->path().'|'.self::canonical($request->getContent()));

        try {
            // In a savepoint, so a lost race does not spoil an open transaction.
            $record = DB::transaction(fn (): PosIdempotencyKey => PosIdempotencyKey::create([
                'pos_connection_id' => $connection->id,
                'key' => $key,
                'request_hash' => $hash,
                'created_at' => now(),
            ]));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) !== '23505') {
                throw $e;
            }

            $record = PosIdempotencyKey::query()->where('pos_connection_id', $connection->id)->where('key', $key)->first();

            if ($record === null) {
                return $next($request);
            }

            // Older than the time keys are kept: a new request with an old key.
            if ($record->created_at->lt(now()->subHours(max(1, (int) config('pos.api.idempotency_hours', 24))))) {
                $record->delete();

                return $this->handle($request, $next);
            }

            if ($record->request_hash !== $hash) {
                return ApiResponse::error(ErrorCode::IdempotencyKeyReused);
            }

            if ($record->completed_at !== null) {
                return response()->json($record->response_body, $record->response_status ?? 200)->header('Idempotent-Replay', 'true');
            }

            // A first attempt that died long ago (a deploy) is taken over by one retry.
            $abandoned = PosIdempotencyKey::query()->whereKey($record->id)->whereNull('completed_at')
                ->where('created_at', '<', now()->subSeconds((int) config('idempotency.abandoned_after_seconds', 120)))
                ->update(['created_at' => now()]) === 1;

            if (! $abandoned) {
                return ApiResponse::error(ErrorCode::RequestInProgress)->header('Retry-After', '1');
            }
        }

        $response = $next($request);

        if ($response->getStatusCode() < 400) {
            $record->forceFill([
                'response_status' => $response->getStatusCode(),
                'response_body' => json_decode((string) $response->getContent(), true),
                'completed_at' => now(),
            ])->save();
        } else {
            // A failure is not kept: a retry after fixing the cause must run.
            $record->delete();
        }

        return $response;
    }

    private static function canonical(string $raw): string
    {
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return $raw;
        }

        $sort = function (array $value) use (&$sort): array {
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as $k => $item) {
                if (is_array($item)) {
                    $value[$k] = $sort($item);
                }
            }

            return $value;
        };

        return (string) json_encode($sort($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
