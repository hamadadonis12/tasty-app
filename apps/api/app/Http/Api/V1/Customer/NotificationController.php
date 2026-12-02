<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The in-app notifications inbox and its settings (audit G-112).
 */
final class NotificationController extends Controller
{
    use ResolvesCustomer;

    /** Newest first, in the reader's language. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $page = DB::table('user_notifications')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->paginate(min((int) $request->integer('per_page', 30), 100));

        $rows = [];
        foreach ($page->items() as $row) {
            $rows[] = self::present((array) $row);
        }

        return ApiResponse::paginated($page->setCollection(collect($rows)));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $replace = json_decode((string) ($row['replace'] ?? '{}'), true) ?: [];

        return [
            'id' => $row['public_id'],
            'type' => $row['type'],
            'title' => __((string) $row['title_key'], $replace),
            'body' => __((string) $row['body_key'], $replace),
            'data' => json_decode((string) ($row['data'] ?? '{}'), true) ?: [],
            'read' => $row['read_at'] !== null,
            'created_at' => Carbon::parse((string) $row['created_at'])->toIso8601String(),
        ];
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        DB::table('user_notifications')
            ->where('user_id', $request->user()->id)
            ->where('public_id', $notification)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return ApiResponse::noContent();
    }

    public function readAll(Request $request): JsonResponse
    {
        DB::table('user_notifications')
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return ApiResponse::noContent();
    }

    public function settings(Request $request): JsonResponse
    {
        return ApiResponse::data($this->settingsOf($request));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_updates' => ['sometimes', 'boolean'],
            'offers' => ['sometimes', 'boolean'],
        ]);

        $customer = $this->customer($request);
        $customer->forceFill(array_filter([
            'notify_order_updates' => $validated['order_updates'] ?? null,
            'notify_offers' => $validated['offers'] ?? null,
        ], fn ($v): bool => $v !== null))->save();

        return ApiResponse::data($this->settingsOf($request));
    }

    /** @return array{order_updates: bool, offers: bool} */
    private function settingsOf(Request $request): array
    {
        $customer = $this->customer($request)->fresh();

        return [
            'order_updates' => (bool) $customer?->getAttribute('notify_order_updates'),
            'offers' => (bool) $customer?->getAttribute('notify_offers'),
        ];
    }
}
