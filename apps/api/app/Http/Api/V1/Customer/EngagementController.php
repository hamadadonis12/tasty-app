<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Disputes\Disputes;
use App\Application\Growth\LoyaltyTiers;
use App\Application\Growth\Referrals;
use App\Application\Ratings\OrderRatings;
use App\Application\Support\SupportCases;
use App\Domain\Disputes\DisputeReason;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\OrderRating;
use App\Models\Referral;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What a customer does around an order: rate it, ask for help, dispute it,
 * and invite friends (audit G-111, G-129, G-123, G-127).
 */
final class EngagementController extends Controller
{
    use ResolvesCustomer;

    // --- Ratings --------------------------------------------------------------

    public function showRating(Request $request, string $order, OrderRatings $ratings): JsonResponse
    {
        $model = $this->ownOrder($request, $order);
        $rating = OrderRating::where('order_id', $model->id)->first();
        $rateable = $rating === null && $model->status->value === 'delivered'
            && $this->withinWindow($model->getAttribute('delivered_at'));

        return ApiResponse::data([
            'rateable' => $rateable,
            // Show the "Rate your order" screen on its own (after delivery,
            // or the next time the app opens) only once per order. The order
            // page still offers rating after that.
            'prompt' => $rateable && $model->getAttribute('rating_prompt_seen_at') === null,
            // Whether a driver can be rated: only when one delivered it.
            'driver_rateable' => $rateable && $ratings->deliveredBy($model) !== null,
            'tags' => OrderRatings::tagChoices(),
            'rating' => $rating === null ? null : $this->rating($rating),
        ]);
    }

    /**
     * The "Rate your order" screen was shown (or skipped): it is not shown
     * on its own again for this order. Safe to repeat.
     */
    public function ratingPromptSeen(Request $request, string $order): JsonResponse
    {
        $model = $this->ownOrder($request, $order);

        if ($model->getAttribute('rating_prompt_seen_at') === null) {
            Order::whereKey($model->id)->whereNull('rating_prompt_seen_at')->update(['rating_prompt_seen_at' => now()]);
        }

        return ApiResponse::data(['prompt' => false]);
    }

    public function rate(Request $request, string $order, OrderRatings $ratings): JsonResponse
    {
        $validated = $request->validate([
            'restaurant_score' => ['required', 'integer', 'between:1,5'],
            'driver_score' => ['nullable', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'restaurant_tags' => ['nullable', 'array', 'max:9'],
            'restaurant_tags.*' => ['string', Rule::in(array_keys(OrderRatings::RESTAURANT_TAGS))],
            'driver_tags' => ['nullable', 'array', 'max:8'],
            'driver_tags.*' => ['string', Rule::in(array_keys(OrderRatings::DRIVER_TAGS))],
        ]);

        $model = $this->ownOrder($request, $order);
        $rating = $ratings->rate(
            $this->customer($request),
            $model,
            (int) $validated['restaurant_score'],
            isset($validated['driver_score']) ? (int) $validated['driver_score'] : null,
            $validated['comment'] ?? null,
            array_values($validated['restaurant_tags'] ?? []),
            array_values($validated['driver_tags'] ?? []),
        );

        // Rated: the screen has done its job and is not offered again.
        Order::whereKey($model->id)->whereNull('rating_prompt_seen_at')->update(['rating_prompt_seen_at' => now()]);

        return ApiResponse::data($this->rating($rating), status: 201);
    }

    // --- Help and disputes ----------------------------------------------------

    /**
     * "Get help" on an order: a support case with a response target.
     */
    public function help(Request $request, string $order, SupportCases $cases): JsonResponse
    {
        $validated = $request->validate([
            'topic' => ['required', Rule::in(['order_late', 'order_wrong', 'payment', 'other'])],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $model = $this->ownOrder($request, $order);
        $case = $cases->open('customer', $validated['topic'], $validated['topic'] === 'order_late' ? 'high' : 'normal',
            $request->user(), $validated['message'] ?? null, 'customer-care', ['order' => $model]);

        return ApiResponse::data([
            'reference' => $case->getAttribute('reference'),
            'status' => $case->getAttribute('status'),
            'respond_by' => $case->getAttribute('respond_by')?->toIso8601String(),
        ], status: 201);
    }

    public function disputeReasons(): JsonResponse
    {
        return ApiResponse::data(array_map(fn (string $code): array => [
            'code' => $code, 'label' => DisputeReason::from($code)->label(),
        ], DisputeReason::forParty('customer')));
    }

    public function openDispute(Request $request, string $order, Disputes $disputes): JsonResponse
    {
        $validated = $request->validate([
            'reason_code' => ['required', Rule::in(DisputeReason::forParty('customer'))],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $dispute = $disputes->open($this->ownOrder($request, $order), 'customer', $request->user(),
            $validated['reason_code'], $validated['description'] ?? null);

        return ApiResponse::data($this->dispute($dispute), status: 201);
    }

    public function disputes(Request $request): JsonResponse
    {
        $customer = $this->customer($request);

        return ApiResponse::data(Dispute::whereHas('order', fn ($q) => $q->where('customer_id', $customer->id))
            ->where('opened_by_party', 'customer')
            ->with('order:id,reference')
            ->orderByDesc('id')->limit(50)->get()
            ->map(fn (Dispute $d): array => $this->dispute($d))->values()->all());
    }

    // --- Referrals and tiers --------------------------------------------------

    public function referral(Request $request, Referrals $referrals, LoyaltyTiers $tiers): JsonResponse
    {
        $customer = $this->customer($request);
        $referredBy = Referral::where('referee_customer_id', $customer->id)->first();

        return ApiResponse::data([
            'code' => $referrals->codeFor($customer),
            'reward_points' => (int) config('growth.referrals.reward_points'),
            'invited' => Referral::where('referrer_customer_id', $customer->id)->count(),
            'rewarded' => Referral::where('referrer_customer_id', $customer->id)->where('status', 'rewarded')->count(),
            'referred_by_code' => $referredBy !== null,
            'tier' => $tiers->tierFor($customer),
            'next_tier' => $tiers->nextTierFor($customer),
        ]);
    }

    public function applyReferral(Request $request, Referrals $referrals): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $referrals->apply($this->customer($request), $validated['code']);

        return ApiResponse::data(['applied' => true], status: 201);
    }

    // --- Support requests (TL-011) -------------------------------------------

    /** The customer's own requests to support, newest first. */
    public function supportCases(Request $request, SupportCases $cases): JsonResponse
    {
        $this->customer($request);

        return ApiResponse::paginated($cases->forRequester($request->user()));
    }

    /** One request and its conversation with support. */
    public function supportCase(Request $request, string $case, SupportCases $cases): JsonResponse
    {
        $this->customer($request);

        return ApiResponse::data($cases->requesterCase($request->user(), $case));
    }

    /** "Contact us": a message to support, about one of their orders or not. */
    public function openSupportCase(Request $request, SupportCases $cases): JsonResponse
    {
        $validated = $request->validate([
            'topic' => ['required', Rule::in(SupportCases::CUSTOMER_TOPICS)],
            'message' => ['required', 'string', 'min:3', 'max:1000'],
            'order_id' => ['nullable', 'uuid'],
        ]);

        $order = isset($validated['order_id']) ? $this->ownOrder($request, (string) $validated['order_id']) : null;
        $case = $cases->openForCustomer($request->user(), (string) $validated['topic'], (string) $validated['message'], $order);

        return ApiResponse::data($cases->requesterCase($request->user(), (string) $case->getAttribute('public_id')), status: 201);
    }

    /** The customer writes again on their own open request. */
    public function addSupportMessage(Request $request, string $case, SupportCases $cases): JsonResponse
    {
        $validated = $request->validate(['message' => ['required', 'string', 'min:1', 'max:1000']]);
        $this->customer($request);

        return ApiResponse::data($cases->addRequesterMessage($request->user(), $case, (string) $validated['message']));
    }

    // --- Helpers --------------------------------------------------------------

    private function withinWindow(mixed $deliveredAt): bool
    {
        return ! $deliveredAt instanceof \DateTimeInterface || $deliveredAt >= now()->subDays(OrderRatings::WINDOW_DAYS);
    }

    private function ownOrder(Request $request, string $publicId): Order
    {
        return Order::where('public_id', $publicId)
            ->where('customer_id', $this->customer($request)->id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array<string, mixed> */
    private function rating(OrderRating $rating): array
    {
        return [
            'id' => $rating->getAttribute('public_id'),
            'restaurant_score' => (int) $rating->getAttribute('restaurant_score'),
            'driver_score' => $rating->getAttribute('driver_score'),
            'comment' => $rating->getAttribute('comment'),
            'restaurant_tags' => array_values((array) ($rating->getAttribute('restaurant_tags') ?? [])),
            'driver_tags' => array_values((array) ($rating->getAttribute('driver_tags') ?? [])),
            'created_at' => $rating->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function dispute(Dispute $dispute): array
    {
        return [
            'id' => $dispute->getAttribute('public_id'),
            'order_reference' => $dispute->getRelationValue('order')?->getAttribute('reference')
                ?? Order::whereKey($dispute->getAttribute('order_id'))->value('reference'),
            'reason_code' => $dispute->getAttribute('reason_code'),
            'reason' => DisputeReason::tryFrom((string) $dispute->getAttribute('reason_code'))?->label(),
            'status' => $dispute->getAttribute('status'),
            'resolution_code' => $dispute->getAttribute('resolution_code'),
            'created_at' => $dispute->getAttribute('created_at')?->toIso8601String(),
        ];
    }
}
