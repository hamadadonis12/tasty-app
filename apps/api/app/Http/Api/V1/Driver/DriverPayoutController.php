<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Drivers\PayoutAccounts;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverPayoutAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Where the driver is paid, as the driver app shows it (tracker G-121).
 * Only masked numbers ever leave the server here: the driver typed theirs,
 * and a phone left unlocked must not show it to whoever picks it up.
 */
final class DriverPayoutController extends Controller
{
    public function __construct(private readonly PayoutAccounts $accounts) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::data($this->summary($this->driver($request)));
    }

    /** A new payout account: checked by TastyLife, used 24 hours later at the earliest. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', Rule::in(['mobile_money', 'bank'])],
            'network' => ['required_if:method,mobile_money', 'nullable', Rule::in(array_keys(PayoutAccounts::NETWORKS))],
            'phone' => ['required_if:method,mobile_money', 'nullable', 'string', 'max:30'],
            'bank_name' => ['required_if:method,bank', 'nullable', 'string', 'max:80'],
            'account_number' => ['required_if:method,bank', 'nullable', 'string', 'max:50'],
            'holder_name' => ['required', 'string', 'max:120'],
        ]);

        $driver = $this->driver($request);
        $this->accounts->submit($driver, $validated);

        return ApiResponse::data($this->summary($driver), status: 201);
    }

    /** @return array<string, mixed> */
    private function summary(Driver $driver): array
    {
        $inUse = $this->accounts->inUse($driver);
        $waiting = $this->accounts->waiting($driver);
        $lastRejected = DriverPayoutAccount::query()->where('driver_id', $driver->id)
            ->where('status', 'rejected')->where('rejected_at', '>', $waiting->submitted_at ?? $inUse->usable_from ?? now()->subYears(10))
            ->latest('rejected_at')->first();

        return [
            'in_use' => $inUse === null ? null : $this->present($inUse, $inUse),
            'waiting' => $waiting === null ? null : $this->present($waiting, $inUse),
            // The last change refused, with why, until a newer one is given.
            'rejected' => $lastRejected === null ? null : $this->present($lastRejected, $inUse) + [
                'reason' => $lastRejected->rejection_reason,
            ],
            'networks' => collect(PayoutAccounts::NETWORKS)
                ->map(fn (string $name, string $code): array => ['code' => $code, 'name' => $name])
                ->values()->all(),
            'hold_hours' => PayoutAccounts::HOLD_HOURS,
        ];
    }

    /** @return array<string, mixed> */
    private function present(DriverPayoutAccount $account, ?DriverPayoutAccount $inUse): array
    {
        return [
            'id' => $account->public_id,
            'method' => $account->method,
            'network' => $account->network,
            'label' => $account->label,
            'state' => $this->accounts->stateOf($account, $inUse),
            'submitted_at' => $account->submitted_at->toIso8601String(),
            'verified_at' => $account->verified_at?->toIso8601String(),
            'usable_from' => $account->usable_from->toIso8601String(),
        ];
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}
