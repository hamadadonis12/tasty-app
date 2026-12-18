<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Growth\LoyaltyProgramme;
use App\Application\Growth\PlusBenefits;
use App\Application\Growth\PlusMembership;
use App\Application\Growth\PlusPlans;
use App\Application\Growth\PlusSettings;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\PlusPlan;
use App\Models\PlusSubscription;
use App\Support\Localized;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * TastyLife Plus for the signed-in customer (docs/ops/tastylife-plus.md):
 * the plans, their membership, joining and cancelling. Signed in only: a
 * guest sees a sign-in prompt in the app, never prices or a balance.
 */
final class PlusController extends Controller
{
    use ResolvesCustomer;

    public function __construct(
        private readonly PlusMembership $membership,
        private readonly PlusPlans $plans,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::data($this->present((int) $this->customer($request)->id));
    }

    /**
     * Join and pay by mobile money. While no provider is connected, or an
     * administrator has not turned paying on, refused with
     * PAYMENT_NOT_POSSIBLE and details.hint "plus_coming_soon"; the app
     * shows "Coming soon" from `payments.available` before it gets here.
     */
    public function join(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'uuid'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'payer_phone' => ['required', 'string', 'max:32'],
        ]);

        $customer = $this->customer($request);
        $plan = PlusPlan::query()->where('public_id', $validated['plan_id'])->where('active', true)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $this->membership->join($customer, $plan, PaymentMethod::from($validated['method']), (string) $validated['payer_phone']);

        return ApiResponse::data($this->present((int) $customer->id), status: 202);
    }

    /**
     * Start the free trial (once, for a customer who never had Plus), while
     * an administrator has it switched on: `trial.available` says so.
     */
    public function trial(Request $request): JsonResponse
    {
        $validated = $request->validate(['plan_id' => ['required', 'uuid']]);

        $customer = $this->customer($request);
        $plan = PlusPlan::query()->where('public_id', $validated['plan_id'])->where('active', true)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $this->membership->startTrial($customer, $plan);

        return ApiResponse::data($this->present((int) $customer->id), status: 201);
    }

    /**
     * Cancel: nothing more is charged, and the benefits last until the end
     * of the period already paid for (or given).
     */
    public function cancel(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $sub = $this->membership->current((int) $customer->id) ?? $this->membership->pending((int) $customer->id);

        if ($sub === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $this->membership->cancel($sub, $request->user());

        return ApiResponse::data($this->present((int) $customer->id));
    }

    /** @return array<string, mixed> */
    private function present(int $customerId): array
    {
        $multiplier = app(LoyaltyProgramme::class)->rules()['plus_multiplier_percent'];
        $current = $this->membership->current($customerId);
        $pending = $current === null ? $this->membership->pending($customerId) : null;
        $sub = $current ?? $pending;
        $plan = $sub === null ? null : PlusPlan::query()->find($sub->plus_plan_id);
        $canPay = $this->membership->canPay();

        return [
            'plans' => $this->plans->active()->map(fn (PlusPlan $p): array => $this->plans->forCustomer($p, $multiplier))->values()->all(),
            /*
             * The customer's membership, or null. `status`: `active` (giving
             * benefits now) or `pending_payment` (waiting for the phone).
             * `source`: `paid`, `trial` or `gift`. `renews`: true when the
             * next period will be asked for at `ends_at`; false when it ends
             * then (cancelled, a trial or a gift, or paying is off).
             */
            'subscription' => $sub === null ? null : [
                'id' => $sub->public_id,
                'status' => $sub->status,
                'source' => $sub->source,
                'plan' => $plan === null ? null : ['id' => $plan->public_id, 'name' => Localized::pick($plan, 'name')],
                'starts_at' => $sub->starts_at?->toIso8601String(),
                'ends_at' => $sub->ends_at?->toIso8601String(),
                'cancelled' => $sub->cancel_at_period_end,
                'renews' => $sub->status === PlusSubscription::ACTIVE && $sub->source === PlusSubscription::PAID && ! $sub->cancel_at_period_end && $canPay,
                'free_deliveries_used_this_month' => app(PlusBenefits::class)->usedThisMonth($customerId),
            ],
            // Whether the app may offer to pay. False: "Coming soon".
            'payments' => [
                'available' => $canPay,
                'methods' => $canPay ? array_map(fn (PaymentMethod $m): string => $m->value, PaymentMethod::cases()) : [],
            ],
            // The free trial a new customer can start once (POST plus/trial).
            'trial' => [
                'available' => $sub === null && $this->membership->trialAvailable($customerId),
                'days' => app(PlusSettings::class)->all()['trial_days'],
            ],
        ];
    }
}
