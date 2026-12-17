<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Risk\RiskContext;
use App\Application\Wallet\WalletCards;
use App\Application\Wallet\WalletLedger;
use App\Application\Wallet\WalletSettings;
use App\Application\Wallet\WalletStatements;
use App\Application\Wallet\WalletTopUps;
use App\Application\Wallet\WalletTransfers;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\WalletTransaction;
use App\Models\WalletTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The customer's wallet (docs/ops/wallet.md): balance, history, top-ups,
 * saved cards and transfers to other TastyLife accounts.
 *
 * Only for a signed-in customer, and only their own wallet. GET wallet
 * always answers, with the switches, so the app knows what to show; every
 * other endpoint is refused with WALLET_UNAVAILABLE while its switch is off.
 */
final class WalletController extends Controller
{
    use ResolvesCustomer;

    public function __construct(
        private readonly WalletSettings $settings,
        private readonly WalletLedger $ledger,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $settings = $this->settings->all();
        $enabled = $this->settings->enabled();
        $methods = app(WalletTopUps::class)->methods();

        return ApiResponse::data([
            // False: hide the Wallet page and the checkout toggle.
            'enabled' => $enabled,
            'balance_centimes' => $enabled ? $this->ledger->balanceFor((int) $customer->id) : 0,
            'currency' => $this->settings->currency(),
            'can_top_up' => $this->settings->topUpsEnabled(),
            'can_send' => $this->settings->transfersEnabled(),
            'can_pay' => $this->settings->payWithWalletEnabled(),
            'top_up_methods' => [
                'mobile_money' => $this->settings->topUpsEnabled() && $methods['mobile_money'],
                'card' => $this->settings->topUpsEnabled() && $methods['card'],
            ],
            // True where no money really moves (local and demo builds).
            'simulated' => $methods['simulated'],
            'limits' => [
                'max_balance_centimes' => (int) $settings['max_balance_centimes'],
                'topup_min_centimes' => (int) $settings['topup']['min_centimes'],
                'topup_max_centimes' => (int) $settings['topup']['max_centimes'],
                'transfer_min_centimes' => (int) $settings['transfer']['min_centimes'],
                'transfer_max_centimes' => (int) $settings['transfer']['max_centimes'],
                'transfer_daily_max_centimes' => (int) $settings['transfer']['daily_max_centimes'],
            ],
            'cards' => $enabled ? app(WalletCards::class)->for($customer)->map(fn ($card): array => WalletCards::present($card))->values()->all() : [],
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $this->settings->require('wallet');
        $validated = $request->validate([
            // topup, payment, refund, sent, received or adjustment
            'kind' => ['nullable', 'string', Rule::in(WalletStatements::FILTERS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return ApiResponse::data(app(WalletStatements::class)->history(
            (int) $this->customer($request)->id,
            $this->settings->currency(),
            $validated,
            (int) ($validated['per_page'] ?? 20),
        ));
    }

    /** Add money by mobile money; the wallet is credited when the provider confirms. */
    public function topUp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount_centimes' => ['required', 'integer', 'min:1'],
            // mobile_money (with method and phone) or card (with card_id).
            'source' => ['nullable', 'string', Rule::in(['mobile_money', 'card'])],
            'method' => ['required_unless:source,card', 'nullable', Rule::enum(PaymentMethod::class)],
            'phone' => ['required_unless:source,card', 'nullable', 'string', 'max:32'],
            'card_id' => ['required_if:source,card', 'nullable', 'uuid'],
        ]);

        $customer = $this->customer($request);
        $topUps = app(WalletTopUps::class);

        if (($validated['source'] ?? 'mobile_money') === 'card') {
            $transaction = $topUps->withCard($customer, (string) $validated['card_id'], (int) $validated['amount_centimes'], (string) $request->header('Idempotency-Key'));

            return ApiResponse::data([
                'status' => 'succeeded',
                'transaction_id' => $transaction->public_id,
                'amount_centimes' => (int) $transaction->amount_centimes,
                'balance_centimes' => $this->ledger->balanceFor((int) $customer->id),
            ], status: 201);
        }

        $payment = $topUps->startMobileMoney($customer, PaymentMethod::from((string) $validated['method']), (string) $validated['phone'], (int) $validated['amount_centimes']);

        return ApiResponse::data([
            // processing: approve on the phone; the wallet updates when the
            // provider confirms (GET customer/payments/{payment_id}).
            'status' => $payment->status->value,
            'payment_id' => $payment->public_id,
            'amount_centimes' => (int) $payment->amount_centimes,
            'failure_reason' => $payment->failure_reason,
        ], status: 201);
    }

    public function topUpStatus(Request $request, string $payment): JsonResponse
    {
        $customer = $this->customer($request);
        $model = Payment::query()->where('public_id', $payment)->where('customer_id', $customer->id)
            ->where('purpose', Payment::FOR_WALLET_TOPUP)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data([
            'status' => $model->status->value,
            'payment_id' => $model->public_id,
            'amount_centimes' => (int) $model->amount_centimes,
            'failure_reason' => $model->failure_reason,
            'credited' => WalletTransaction::query()->where('payment_id', $model->id)->exists(),
            'balance_centimes' => $this->ledger->balanceFor((int) $customer->id),
        ]);
    }

    public function cardSetup(Request $request): JsonResponse
    {
        return ApiResponse::data(app(WalletCards::class)->startSetup($this->customer($request)), status: 201);
    }

    public function removeCard(Request $request, string $card): JsonResponse
    {
        app(WalletCards::class)->remove($this->customer($request), $card);

        return ApiResponse::data(['removed' => true]);
    }

    /** Who a number belongs to, before sending: "Amani K." and a masked number. */
    public function recipient(Request $request): JsonResponse
    {
        $validated = $request->validate(['phone' => ['required', 'string', 'max:32']]);
        $found = app(WalletTransfers::class)->recipient($this->customer($request), (string) $validated['phone']);

        return ApiResponse::data(['name' => $found['name'], 'phone' => $found['phone']]);
    }

    /** Step one of sending money: checks everything and texts a code to the sender. */
    public function prepareTransfer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'amount_centimes' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:140'],
        ]);

        $prepared = app(WalletTransfers::class)->prepare(
            $this->customer($request),
            (string) $validated['phone'],
            (int) $validated['amount_centimes'],
            $validated['note'] ?? null,
            RiskContext::fromRequest($request),
        );

        return ApiResponse::data([
            'transfer' => self::transfer($prepared['transfer']),
            'recipient' => $prepared['recipient'],
            'confirmation' => ['method' => 'otp'] + $prepared['code'],
        ], status: 201);
    }

    /** Step two: the code moves the money. Safe to retry. */
    public function confirmTransfer(Request $request, string $transfer): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:12']]);
        $customer = $this->customer($request);
        $done = app(WalletTransfers::class)->confirm($customer, $transfer, (string) $validated['code'], $request->ip());

        return ApiResponse::data([
            'transfer' => self::transfer($done),
            'balance_centimes' => $this->ledger->balanceFor((int) $customer->id),
        ]);
    }

    public function cancelTransfer(Request $request, string $transfer): JsonResponse
    {
        return ApiResponse::data(['transfer' => self::transfer(app(WalletTransfers::class)->cancel($this->customer($request), $transfer))]);
    }

    /** @return array<string, mixed> */
    private static function transfer(WalletTransfer $transfer): array
    {
        return [
            'id' => $transfer->public_id,
            // awaiting_confirmation, completed, cancelled, expired or reversed
            'status' => $transfer->status,
            'amount_centimes' => $transfer->amount_centimes,
            'currency' => $transfer->currency,
            'note' => $transfer->getAttribute('note'),
            'expires_at' => $transfer->expires_at->toIso8601String(),
            'confirmed_at' => $transfer->confirmed_at?->toIso8601String(),
        ];
    }
}
