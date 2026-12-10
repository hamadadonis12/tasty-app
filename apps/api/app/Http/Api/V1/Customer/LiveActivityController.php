<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\LiveActivityToken;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * The push token of an iPhone Live Activity for one of the customer's orders.
 *
 * The app starts the order card on the lock screen and in the Dynamic Island,
 * and iOS gives that card its own push token. Sent here, it lets the API keep
 * the card up to date while the app is closed (LiveActivities). Only for the
 * customer's own order; a finished order stores nothing, as there is nothing
 * left to update. The card's language is the app's (Accept-Language).
 */
final class LiveActivityController extends Controller
{
    use ResolvesCustomer;

    /** At most this many cards per order: one per phone is the normal case. */
    private const MAX_PER_ORDER = 5;

    public function store(Request $request, string $order): JsonResponse
    {
        $model = $this->ownOrder($request, $order);

        $validated = $request->validate([
            // APNs tokens are hexadecimal.
            'token' => ['required', 'string', 'min:16', 'max:512', 'regex:/^[A-Fa-f0-9]+$/'],
            'install_id' => ['nullable', 'string', 'max:64'],
        ]);

        if ($model->status->isTerminal()) {
            return ApiResponse::noContent();
        }

        $installId = $validated['install_id'] ?? null;

        // A phone's new card for this order replaces its old one.
        if ($installId !== null) {
            LiveActivityToken::where('order_id', $model->id)->where('install_id', $installId)
                ->where('token', '!=', $validated['token'])->delete();
        }

        LiveActivityToken::updateOrCreate(
            ['order_id' => $model->id, 'token' => $validated['token']],
            [
                'user_id' => $request->user()?->getKey(),
                'install_id' => $installId,
                'locale' => mb_substr(App::getLocale(), 0, 8),
            ],
        );

        // Never more than a few per order, newest kept.
        $keep = LiveActivityToken::where('order_id', $model->id)->orderByDesc('id')->limit(self::MAX_PER_ORDER)->pluck('id');
        LiveActivityToken::where('order_id', $model->id)->whereNotIn('id', $keep)->delete();

        return ApiResponse::noContent();
    }

    /** The card was ended on the phone: stop sending to it. */
    public function destroy(Request $request, string $order): JsonResponse
    {
        $model = $this->ownOrder($request, $order);

        $validated = $request->validate([
            'token' => ['nullable', 'string', 'max:512'],
            'install_id' => ['nullable', 'string', 'max:64'],
        ]);

        $query = LiveActivityToken::where('order_id', $model->id);

        if (($validated['token'] ?? null) !== null) {
            $query->where('token', $validated['token']);
        } elseif (($validated['install_id'] ?? null) !== null) {
            $query->where('install_id', $validated['install_id']);
        }

        $query->delete();

        return ApiResponse::noContent();
    }

    private function ownOrder(Request $request, string $publicId): Order
    {
        return Order::where('public_id', $publicId)
            ->where('customer_id', $this->customer($request)->id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}
