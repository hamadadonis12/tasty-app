<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\CartValidator;
use App\Application\Customers\OrderPlacement;
use App\Application\Customers\QuoteBook;
use App\Application\Growth\DiscountCodes;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Http\Api\V1\Resources\CustomerOrderResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Ordering, from cart to doorstep.
 *
 * Two things are true of every route here. Nothing takes a customer id - the
 * account comes from the token, and owned records are looked up scoped by
 * customer_id rather than fetched and then checked, so another customer's
 * order is indistinguishable from one that does not exist. And nothing the
 * client sends about money is believed: totals, fees, discounts and points all
 * come back from the server, computed inside the order transaction.
 */
final class OrderController extends Controller
{
    use ResolvesCustomer;

    public function __construct(
        private readonly CartValidator $cart,
        private readonly OrderPlacement $orders,
        private readonly OrderStateMachine $stateMachine,
    ) {}

    /**
     * Price a cart without placing it.
     *
     * Advisory, and says so. It is what the checkout screen renders, but it is
     * already stale by the time it is drawn - an item can sell out between
     * this call and Confirm - so the create endpoint repeats every check
     * rather than trusting anything returned here.
     *
     * Open to guests: a cart is built before anyone signs in, and the sign-in
     * gate belongs at Confirm, not at the point of seeing a total.
     */
    public function validateCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'uuid'],
            // "pickup": the customer collects it, so no address (G-131).
            'fulfilment' => ['nullable', Rule::in([CartValidator::DELIVERY, CartValidator::PICKUP])],
            'address_id' => ['nullable', 'uuid'],
            'lat' => ['exclude_if:fulfilment,pickup', 'required_without:address_id', 'numeric', 'between:-90,90'],
            'lng' => ['exclude_if:fulfilment,pickup', 'required_without:address_id', 'numeric', 'between:-180,180'],
            'client_subtotal_centimes' => ['nullable', 'integer', 'min:0'],
            'discount_code' => ['nullable', 'string', 'max:32'],
        ] + $this->lineRules());

        $fulfilment = $validated['fulfilment'] ?? CartValidator::DELIVERY;
        $branch = $this->branch($validated['branch_id']);
        [$lat, $lng] = $fulfilment === CartValidator::PICKUP ? [null, null] : $this->coordinates($request, $validated);

        $result = $this->cart->validate(
            $branch,
            $validated['lines'],
            $lat,
            $lng,
            isset($validated['client_subtotal_centimes']) ? (int) $validated['client_subtotal_centimes'] : null,
            fulfilment: $fulfilment,
        );

        /*
         * A locked quote (audit G-119): placing the order with this id within
         * its time charges exactly these amounts. Bound to the customer when
         * signed in; a guest's quote is claimed by whoever places it.
         */
        $user = $request->user();
        $customer = $user === null ? null : Customer::query()->where('user_id', $user->id)->first();
        $quote = app(QuoteBook::class)->issue($customer, $branch, $validated['lines'], $result);
        $discount = $this->discountPreview($request, $validated['discount_code'] ?? null, $branch, $result);

        return ApiResponse::data([
            'branch_id' => $branch->public_id,
            'currency' => $result['currency'],
            'discount' => $discount,
            'lines' => array_map(fn (array $line): array => [
                'item_id' => $line['item_id'],
                'combo_id' => $line['combo_id'] ?? null,
                'components' => $line['components'] ?? null,
                'name' => $line['name'],
                'quantity' => $line['quantity'],
                'unit_price_centimes' => $line['unit_price_centimes'],
                'line_total_centimes' => $line['line_total_centimes'],
                'notes' => $line['notes'],
                'modifiers' => $line['modifiers'],
            ], $result['lines']),
            'subtotal_centimes' => $result['subtotal_centimes'],
            'delivery_fee_centimes' => $result['delivery_fee_centimes'],
            'delivery_fee_basis' => $result['delivery_fee_basis'],
            // Fee rules and tax (audit G-115). Zero when none are configured.
            'small_order_fee_centimes' => $result['small_order_fee_centimes'],
            'minimum_order_centimes' => $result['minimum_order_centimes'],
            'tax' => $result['tax'],
            'total_centimes' => $result['total_centimes'],
            'fulfilment' => $result['fulfilment'],
            'changes' => $result['changes'],
            'orderable' => $result['orderable'],
            // Null when the cart cannot be ordered as it stands.
            'quote' => $quote === null ? null : [
                'id' => $quote->public_id,
                'expires_at' => $quote->expires_at->toIso8601String(),
                'locked_minutes' => QuoteBook::lockMinutes(),
            ],
        ], meta: [
            // Stated in the response, not only in the documentation.
            'advisory' => true,
            'note' => __('Prices and availability are confirmed again when the order is placed.'),
        ]);
    }

    /**
     * Place the order.
     *
     * Requires an Idempotency-Key. A POST without one is refused rather than
     * quietly accepted, because a retried request with no key is a second
     * order, and the person it costs is the customer.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'uuid'],
            'fulfilment' => ['nullable', Rule::in([CartValidator::DELIVERY, CartValidator::PICKUP])],
            // Not needed for a pickup (G-131).
            'address_id' => ['required_unless:fulfilment,pickup', 'nullable', 'uuid'],
            // The quote from cart/validate (G-119). Optional, so older app
            // versions keep working; with it, the quoted amounts are charged.
            'quote_id' => ['nullable', 'uuid'],
            'loyalty_points' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'delivery_instructions' => ['nullable', 'string', 'max:500'],
            // Only ever used to detect disagreement; never what the customer
            // is charged.
            'client_subtotal_centimes' => ['nullable', 'integer', 'min:0'],
            // The full bill (food + delivery fee) from the quote the customer
            // confirmed. Required: an order is never placed at a total nobody
            // was shown (audit G-155).
            'client_total_centimes' => ['required', 'integer', 'min:0'],
            'discount_code' => ['nullable', 'string', 'max:32'],
        ] + $this->lineRules());

        $customer = $this->customer($request);
        $fulfilment = $validated['fulfilment'] ?? CartValidator::DELIVERY;
        $address = $fulfilment === CartValidator::PICKUP || ! isset($validated['address_id'])
            ? null
            : $this->ownAddress($request, $validated['address_id']);

        $order = $this->orders->place(
            $customer,
            $this->branch($validated['branch_id']),
            $address,
            $validated['lines'],
            (string) $request->header('Idempotency-Key'),
            loyaltyPointsToRedeem: (int) ($validated['loyalty_points'] ?? 0),
            deliveryInstructions: $validated['delivery_instructions'] ?? null,
            clientSubtotalCentimes: isset($validated['client_subtotal_centimes'])
                ? (int) $validated['client_subtotal_centimes']
                : null,
            clientTotalCentimes: (int) $validated['client_total_centimes'],
            fulfilment: $fulfilment,
            quoteId: $validated['quote_id'] ?? null,
            discountCode: $validated['discount_code'] ?? null,
        );

        return ApiResponse::data(CustomerOrderResource::make($order), status: 201);
    }

    /** The customer's own order history, newest first. */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $orders = Order::where('customer_id', $this->customer($request)->id)
            ->with(['items', 'branch.restaurant'])
            ->orderByDesc('placed_at')
            ->orderByDesc('id')
            ->paginate((int) $request->integer('per_page', 20));

        $orders->setCollection(
            $orders->getCollection()->map(fn (Order $order): array => CustomerOrderResource::summary($order))
        );

        return ApiResponse::data($orders);
    }

    /** The one order still on its way, if there is one. */
    public function active(Request $request): JsonResponse
    {
        $order = Order::where('customer_id', $this->customer($request)->id)
            ->whereNotIn('status', ['delivered', 'cancelled'])
            ->with(['items.modifiers', 'branch.restaurant'])
            ->orderByDesc('placed_at')
            ->first();

        // Null rather than 404: "you have nothing in flight" is a normal
        // answer to this question, not a missing resource.
        return ApiResponse::data($order === null ? null : CustomerOrderResource::make($order));
    }

    public function show(Request $request, string $order): JsonResponse
    {
        return ApiResponse::data(CustomerOrderResource::make($this->ownOrder($request, $order)));
    }

    /**
     * The customer cancels their own order.
     *
     * Only while the restaurant has not accepted it. After that the kitchen
     * may already be cooking, and cancelling is for the restaurant or
     * TastyLife support (audit G-137).
     */
    public function cancel(Request $request, string $order): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $model = $this->ownOrder($request, $order);

        if ($model->status !== OrderStatus::Placed) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'from' => $model->status->value,
                'to' => OrderStatus::Cancelled->value,
                'hint' => 'restaurant_already_accepted',
            ], __('The restaurant has already accepted this order. Contact TastyLife support to cancel it.'));
        }

        $this->stateMachine->transition(
            $model,
            OrderStatus::Cancelled,
            $request->user(),
            // The customer's own words if they gave any, otherwise a code
            // (audit NF-054).
            trim((string) ($validated['reason'] ?? '')) ?: 'cancelled_by_customer',
            CancellationReason::CustomerCancelled,
        );

        return ApiResponse::data(CustomerOrderResource::make($this->ownOrder($request, $order)));
    }

    /** Where this order is now, and where the driver carrying it is. */
    public function tracking(Request $request, string $order): JsonResponse
    {
        $model = $this->ownOrder($request, $order);

        return ApiResponse::data(
            CustomerOrderResource::tracking($model, $model->delivery)
        );
    }

    /**
     * The customer's own order, or nothing.
     *
     * Scoped in the query rather than fetched and then checked: an order
     * belonging to someone else returns exactly what a made-up id returns, so
     * the endpoint cannot be used to discover which references exist.
     */
    private function ownOrder(Request $request, string $publicId): Order
    {
        $order = Order::where('public_id', $publicId)
            ->where('customer_id', $this->customer($request)->id)
            ->with(['items.modifiers', 'branch.restaurant', 'delivery.driver.user', 'delivery.driver.currentLocation'])
            ->first();

        if ($order === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $order;
    }

    private function branch(string $publicId): Branch
    {
        $branch = Branch::where('public_id', $publicId)->with('restaurant')->first();

        if ($branch === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $branch;
    }

    /**
     * What a discount code would take off, shown before the order is placed
     * (audit G-127). A refused code comes back with its reason rather than
     * failing the whole quote; placement checks it again.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>|null
     */
    private function discountPreview(Request $request, ?string $code, Branch $branch, array $result): ?array
    {
        if ($code === null || trim($code) === '') {
            return null;
        }

        $user = $request->user();
        $customer = $user === null ? null : Customer::where('user_id', $user->getKey())->first();

        if ($customer === null) {
            return ['code' => DiscountCodes::normalise($code), 'valid' => false, 'reason' => 'sign_in_required',
                'message' => __('Sign in to use a discount code.'), 'amount_minor' => 0];
        }

        try {
            $quote = app(DiscountCodes::class)->quote($code, $customer, $branch,
                Money::of((int) $result['subtotal_centimes'], (string) $result['currency']));

            return ['code' => $quote['code'], 'valid' => true, 'reason' => null, 'message' => null, 'amount_minor' => $quote['amount_minor']];
        } catch (DomainException $e) {
            return ['code' => DiscountCodes::normalise($code), 'valid' => false,
                'reason' => $e->details['reason'] ?? $e->errorCode->value, 'message' => $e->getMessage(), 'amount_minor' => 0];
        }
    }

    /**
     * @return array<int, float>
     */
    private function coordinates(Request $request, array $validated): array
    {
        if (isset($validated['address_id'])) {
            // An address id only means something for a signed-in customer, and
            // only their own.
            if ($request->user() === null) {
                throw DomainException::of(ErrorCode::Unauthenticated);
            }

            $address = $this->ownAddress($request, $validated['address_id']);

            return [(float) $address->lat, (float) $address->lng];
        }

        return [(float) $validated['lat'], (float) $validated['lng']];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function lineRules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            // A dish, or a combo sold at its bundle price (audit G-125).
            'lines.*.item_id' => ['required_without:lines.*.combo_id', 'nullable', 'uuid'],
            'lines.*.combo_id' => ['nullable', 'uuid'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:50'],
            'lines.*.modifier_ids' => ['nullable', 'array', 'max:20'],
            'lines.*.modifier_ids.*' => ['uuid'],
            'lines.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
