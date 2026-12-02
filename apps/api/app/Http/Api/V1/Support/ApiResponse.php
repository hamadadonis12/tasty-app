<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Support;

use App\Domain\Shared\ErrorCode;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Str;

/**
 * The single response shape.
 *
 * Success is {data, meta}; failure is {error:{code, message, details,
 * request_id}}. Every endpoint goes through here so a client can parse any
 * response without knowing which endpoint produced it.
 */
final class ApiResponse
{
    public static function data(mixed $data, array $meta = [], int $status = 200): JsonResponse
    {
        if ($data instanceof AbstractPaginator) {
            return self::paginated($data, $meta, $status);
        }

        return response()->json([
            'data' => $data instanceof Arrayable ? $data->toArray() : $data,
            'meta' => $meta + ['request_id' => self::requestId()],
        ], $status);
    }

    public static function paginated(AbstractPaginator $paginator, array $meta = [], int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => $paginator->items(),
            'meta' => $meta + [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => method_exists($paginator, 'total') ? $paginator->total() : null,
                'request_id' => self::requestId(),
            ],
        ], $status);
    }

    public static function error(ErrorCode $code, array $details = [], ?string $message = null): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code->value,
                'message' => $message ?? $code->message(),
                'details' => (object) $details,
                'request_id' => self::requestId(),
            ],
        ], $code->httpStatus());
    }

    public static function noContent(): JsonResponse
    {
        return response()->json(null, 204);
    }

    /**
     * Correlates a client-visible failure with the server log without putting
     * anything sensitive in the response.
     */
    private static function requestId(): string
    {
        return request()->attributes->get('request_id')
            ?? tap((string) Str::uuid(), fn (string $id) => request()->attributes->set('request_id', $id));
    }
}
