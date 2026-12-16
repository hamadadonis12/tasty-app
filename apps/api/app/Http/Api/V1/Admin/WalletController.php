<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Customers\ReviewerShortNames;
use App\Application\Wallet\WalletAdjustments;
use App\Application\Wallet\WalletLedger;
use App\Application\Wallet\WalletReports;
use App\Application\Wallet\WalletSettings;
use App\Application\Wallet\WalletStatements;
use App\Application\Wallet\WalletTransfers;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\WalletTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The wallet in the admin console (docs/ops/wallet.md): its switches and
 * limits, a customer's wallet, manual adjustments, transfer reversals and
 * the totals of customer money held. Finance only (admin.finance.manage);
 * every change is on the audit trail.
 */
final class WalletController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly WalletSettings $settings,
        private readonly WalletLedger $ledger,
    ) {}

    public function settings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        return ApiResponse::data($this->settingsPayload());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $this->settings->update($request->all(), $request->user(), app(WalletReports::class)->moneyHeld());

        return ApiResponse::data($this->settingsPayload());
    }

    public function customer(Request $request, string $customer): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', WalletStatements::FILTERS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $model = $this->findCustomer($customer);
        $currency = $this->settings->currency();

        $transfers = WalletTransfer::query()
            ->where(fn ($q) => $q->where('sender_customer_id', $model->id)->orWhere('recipient_customer_id', $model->id))
            ->orderByDesc('id')->limit(50)->get();

        return ApiResponse::data([
            'customer' => [
                'id' => $model->public_id,
                'name' => trim($model->getAttribute('first_name').' '.$model->getAttribute('last_name')),
            ],
            'balance_centimes' => $this->ledger->balanceFor((int) $model->id, $currency),
            'currency' => $currency,
            'entries' => app(WalletStatements::class)->history((int) $model->id, $currency, $validated, (int) ($validated['per_page'] ?? 50), forStaff: true),
            'transfers' => $transfers->map(fn (WalletTransfer $t): array => $this->transfer($t, (int) $model->id))->values()->all(),
        ]);
    }

    public function adjust(Request $request, string $customer): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            // Positive adds money, negative takes it.
            'amount_centimes' => ['required', 'integer', 'not_in:0', 'min:-100000000000', 'max:100000000000'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $transaction = app(WalletAdjustments::class)->adjust(
            $this->findCustomer($customer),
            (int) $validated['amount_centimes'],
            trim((string) $validated['reason']),
            $request->user(),
            (string) $request->header('Idempotency-Key'),
        );

        return ApiResponse::data([
            'transaction_id' => $transaction->public_id,
            'balance_centimes' => $this->ledger->balanceFor((int) $this->findCustomer($customer)->id),
        ], status: 201);
    }

    public function transfers(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:awaiting_confirmation,completed,cancelled,expired,reversed'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = WalletTransfer::query()
            ->when($validated['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 50));
        $page->setCollection($page->getCollection()->map(fn (WalletTransfer $t): array => $this->transfer($t, null)));

        return ApiResponse::data($page);
    }

    public function reverse(Request $request, string $transfer): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        $reversed = app(WalletTransfers::class)->reverse($transfer, $request->user(), trim((string) $validated['reason']));

        return ApiResponse::data($this->transfer($reversed, null));
    }

    public function report(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : now()->subDays(30)->startOfDay();
        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : now()->endOfDay();

        return ApiResponse::data(app(WalletReports::class)->totals($from, $to));
    }

    /** @return array<string, mixed> */
    private function settingsPayload(): array
    {
        return [
            'settings' => $this->settings->all(),
            // Shown above the switches on the settings page.
            'licence_notice' => __('Holding customers\' money and letting them send it to each other is electronic money. In the DRC it needs an e-money licence from the Banque Centrale du Congo or a licensed partner who holds the money. Keep these switches off in production until that is in place.'),
            'money_held' => app(WalletReports::class)->moneyHeld(),
        ];
    }

    private function findCustomer(string $publicId): Customer
    {
        return Customer::query()->where('public_id', $publicId)->first() ?? throw DomainException::of(ErrorCode::NotFound);
    }

    /** @return array<string, mixed> */
    private function transfer(WalletTransfer $transfer, ?int $viewerId): array
    {
        $people = Customer::query()->whereIn('id', [$transfer->sender_customer_id, $transfer->recipient_customer_id])
            ->get(['id', 'public_id', 'first_name', 'last_name'])->keyBy('id');
        $person = fn (int $id): ?array => ($p = $people->get($id)) === null ? null : [
            'id' => $p->public_id,
            'name' => ReviewerShortNames::shortName((string) $p->getAttribute('first_name'), (string) $p->getAttribute('last_name')),
        ];

        return [
            'id' => $transfer->public_id,
            'status' => $transfer->status,
            'direction' => $viewerId === null ? null : ($transfer->sender_customer_id === $viewerId ? 'sent' : 'received'),
            'amount_centimes' => $transfer->amount_centimes,
            'currency' => $transfer->currency,
            'note' => $transfer->getAttribute('note'),
            'sender' => $person($transfer->sender_customer_id),
            'recipient' => $person($transfer->recipient_customer_id),
            'device' => $transfer->getAttribute('device_label'),
            'created_at' => $transfer->created_at?->toIso8601String(),
            'confirmed_at' => $transfer->confirmed_at?->toIso8601String(),
            'reversed_at' => $transfer->reversed_at?->toIso8601String(),
            'reversal_reason' => $transfer->getAttribute('reversal_reason'),
        ];
    }
}
