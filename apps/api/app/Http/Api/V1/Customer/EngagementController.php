<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Cities\CityDirectory;
use App\Application\Disputes\AutoResolution;
use App\Application\Disputes\DisputePhotos;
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
use Illuminate\Http\UploadedFile;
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

    /**
     * Report a problem on an order (package "After ordering", item 2): the
     * reason, the lines it is about and how many of each, a comment and up
     * to three photos (multipart). Small, clear problems are settled at once
     * by the automatic rules (AutoResolution); the answer says what happened
     * in a sentence the app shows as it is.
     */
    public function openDispute(Request $request, string $order, Disputes $disputes, DisputePhotos $photos, AutoResolution $auto): JsonResponse
    {
        $maxPhotos = DisputePhotos::maxPerReport();
        $validated = $request->validate([
            'reason_code' => ['required', Rule::in(DisputeReason::forParty('customer'))],
            // What happened, in words, on every report (QA D7, D11).
            'description' => ['required', 'string', 'min:'.Disputes::DESCRIPTION_MIN, 'max:2000'],
            'items' => ['nullable', 'array', 'max:50'],
            'items.*.line_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'photos' => ['nullable', 'array', 'max:'.$maxPhotos],
            'photos.*' => ['file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:'.DisputePhotos::maxKilobytes()],
        ]);

        // Without the lines (an older app), the amount is unknown: such a
        // report always goes to a person (AutoResolution: no_amount).
        $model = $this->ownOrder($request, $order);
        $items = array_map(fn (array $i): array => ['line_id' => (string) $i['line_id'], 'quantity' => (int) $i['quantity']], array_values($validated['items'] ?? []));

        $dispute = $disputes->open($model, 'customer', $request->user(), $validated['reason_code'], (string) $validated['description'], $items);

        $files = array_values(array_filter((array) $request->file('photos', []), fn ($f): bool => $f instanceof UploadedFile));
        foreach ($files as $i => $file) {
            $photos->store($dispute, $file, "photos.{$i}");
        }

        $result = $auto->consider($dispute, $model, count($files));
        $fresh = $dispute->fresh() ?? $dispute;

        // The case reference and the time support answers by (plan S2), the
        // lines and what the automatic rules decided (After ordering).
        return ApiResponse::data($disputes->forCustomer($fresh) + $this->dispute($fresh) + [
            'result' => $this->result($dispute, $model, $result),
        ], status: 201);
    }

    /**
     * A photo for the customer's own open report (plan S2): the missing
     * drink, the wrong dish. Multipart, one photo per request, up to
     * support.dispute_photos.max_per_report on a report. Kept private and
     * without its location data; answered with the report as it is now.
     */
    public function addDisputePhoto(Request $request, string $dispute, Disputes $disputes): JsonResponse
    {
        $validated = $request->validate([
            'photo' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:'.Disputes::photoMaxKilobytes()],
        ]);
        $this->customer($request);

        $photo = $disputes->addPhoto($dispute, $request->user(), $validated['photo']);

        return ApiResponse::data($disputes->forCustomer($photo->dispute()->firstOrFail()), status: 201);
    }

    public function disputes(Request $request, Disputes $disputes): JsonResponse
    {
        $customer = $this->customer($request);

        return ApiResponse::data(Dispute::whereHas('order', fn ($q) => $q->where('customer_id', $customer->id))
            ->where('opened_by_party', 'customer')
            ->with(['order:id,reference,public_id', 'photos'])
            ->orderByDesc('id')->limit(50)->get()
            ->map(fn (Dispute $d): array => $disputes->forCustomer($d) + $this->dispute($d))->values()->all());
    }

    /** One of the customer's own problem reports. */
    public function showDispute(Request $request, string $dispute, Disputes $disputes): JsonResponse
    {
        $customer = $this->customer($request);
        $model = Dispute::where('public_id', $dispute)
            ->where('opened_by_party', 'customer')
            ->whereHas('order', fn ($q) => $q->where('customer_id', $customer->id))
            ->with(['order:id,reference,public_id', 'photos'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data($disputes->forCustomer($model) + $this->dispute($model));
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
        $order = $dispute->getRelationValue('order') ?? Order::whereKey($dispute->getAttribute('order_id'))->first(['id', 'reference', 'public_id']);

        return [
            'id' => $dispute->getAttribute('public_id'),
            'order_id' => $order?->getAttribute('public_id'),
            'order_reference' => $order?->getAttribute('reference'),
            'reason_code' => $dispute->getAttribute('reason_code'),
            'reason' => DisputeReason::tryFrom((string) $dispute->getAttribute('reason_code'))?->label(),
            'description' => $dispute->getAttribute('description'),
            'status' => $dispute->getAttribute('status'),
            'resolution_code' => $dispute->getAttribute('resolution_code'),
            'resolution_amount_minor' => $dispute->getAttribute('resolution_amount_minor'),
            'currency' => $dispute->getAttribute('currency'),
            // The lines chosen and what they cost when ordered.
            'items' => array_map(fn (array $i): array => [
                'line_id' => $i['line_id'] ?? null, 'name' => $i['name'] ?? '', 'quantity' => (int) ($i['quantity'] ?? 0), 'value_minor' => (int) ($i['value_minor'] ?? 0),
            ], array_values((array) ($dispute->getAttribute('items') ?? []))),
            'claimed_minor' => $dispute->getAttribute('claimed_minor'),
            // Settled by the automatic rules rather than by a person.
            'settled_automatically' => $dispute->getAttribute('auto_resolved_at') !== null,
            'photos' => $dispute->photos()->get()->map(fn ($p): array => DisputePhotos::present($p))->values()->all(),
            'created_at' => $dispute->getAttribute('created_at')?->toIso8601String(),
            'resolved_at' => $dispute->getAttribute('resolved_at')?->toIso8601String(),
        ];
    }

    /**
     * What happened, in a sentence: settled ('points', 'refund') or a case
     * for a person ('case', with when to expect an answer).
     *
     * @param  array{outcome: string, amount_minor: int, points: ?int, reason: ?string}  $result
     * @return array<string, mixed>
     */
    private function result(Dispute $dispute, Order $order, array $result): array
    {
        $respondBy = $result['outcome'] === 'case' ? app(SupportCases::class)->respondByForDispute($dispute) : null;
        // On the restaurant's clock, which is the customer's.
        $timezone = app(CityDirectory::class)->timezone((int) $order->branch()->value('city_id'));
        $local = $respondBy?->copy()->setTimezone($timezone)->format('H:i');

        return [
            'outcome' => $result['outcome'],
            'amount_minor' => $result['outcome'] === 'case' ? null : $result['amount_minor'],
            'points' => $result['points'],
            'respond_by' => $respondBy?->toIso8601String(),
            'message' => AutoResolution::message($result, $local),
        ];
    }
}
