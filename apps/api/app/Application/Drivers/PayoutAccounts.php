<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Driver;
use App\Models\DriverPayoutAccount;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where a driver is paid (tracker G-121).
 *
 * A mobile money number on one of the networks, or a bank account. The rules
 * that keep a driver's pay from being redirected:
 *
 * - the number is encrypted at rest; everywhere but the verifier's screen it
 *   is shown masked ("M-Pesa ••• 4521");
 * - every change is a new record, written to the audit log, and the driver is
 *   told at once by notification, so a change they did not make is noticed;
 * - an administrator verifies it (with the separate payout permission)
 *   before it is used;
 * - and it is not used for a payout until 24 hours after the change, even
 *   once verified. Until then the previous verified account stays in use.
 */
final class PayoutAccounts
{
    /** Mobile money networks in the DRC, with the name drivers know them by. */
    public const NETWORKS = [
        'mpesa' => 'M-Pesa',
        'orange_money' => 'Orange Money',
        'airtel_money' => 'Airtel Money',
        'afrimoney' => 'Afrimoney',
    ];

    /** How long a change waits before it can be used for a payout. */
    public const HOLD_HOURS = 24;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EventBus $events,
    ) {}

    /**
     * The driver gives a new payout account. It replaces one still waiting
     * for review; the account in use stays in use until this one is verified
     * and its 24 hours have passed.
     *
     * @param  array<string, mixed>  $input  method, network, phone, holder_name, bank_name, account_number
     */
    public function submit(Driver $driver, array $input): DriverPayoutAccount
    {
        [$method, $network, $details, $label] = self::normalise($input);

        return DB::transaction(function () use ($driver, $method, $network, $details, $label): DriverPayoutAccount {
            // One change at a time: a second one while the first waits for
            // review takes its place.
            Driver::query()->whereKey($driver->id)->lockForUpdate()->first();
            $replaced = DriverPayoutAccount::query()
                ->where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->get();
            foreach ($replaced as $old) {
                $old->forceFill(['status' => 'withdrawn'])->save();
            }

            $account = DriverPayoutAccount::create([
                'driver_id' => $driver->id,
                'method' => $method,
                'network' => $network,
                'details' => $details,
                'label' => $label,
                'status' => 'pending',
                'submitted_at' => now(),
                'usable_from' => now()->addHours(self::HOLD_HOURS),
            ]);

            $actor = User::query()->find($driver->user_id);
            $this->audit->record('driver.payout_account.submitted', $account, $actor,
                before: ['in_use' => $this->inUse($driver)?->label, 'withdrawn' => $replaced->pluck('label')->all()],
                after: ['label' => $label, 'method' => $method],
            );

            // Told at once, on their phone: a change they did not make is
            // caught before anything is paid to it.
            $this->events->notify((int) $driver->user_id, 'driver', [
                EventBus::translatable('Payout account changed'),
                EventBus::translatable('Your earnings will be paid to :label once it is checked, at the earliest in 24 hours. If you did not make this change, call TastyLife support now.'),
            ], ['label' => $label], ['type' => 'driver.payout_account_changed']);

            return $account;
        });
    }

    /** An administrator confirms the account belongs to the driver. */
    public function verify(DriverPayoutAccount $account, User $actor): DriverPayoutAccount
    {
        return DB::transaction(function () use ($account, $actor): DriverPayoutAccount {
            $locked = DriverPayoutAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            self::mustBePending($locked);

            $locked->forceFill([
                'status' => 'verified',
                'verified_at' => now(),
                'verified_by_user_id' => $actor->id,
            ])->save();

            $this->audit->record('driver.payout_account.verified', $locked, $actor,
                before: ['status' => 'pending'],
                after: ['status' => 'verified', 'label' => $locked->label, 'usable_from' => $locked->usable_from->toIso8601String()],
            );

            return $locked;
        });
    }

    public function reject(DriverPayoutAccount $account, User $actor, string $reason): DriverPayoutAccount
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reason' => [__('Say why the account is refused.')]]);
        }

        return DB::transaction(function () use ($account, $actor, $reason): DriverPayoutAccount {
            $locked = DriverPayoutAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            self::mustBePending($locked);

            $locked->forceFill([
                'status' => 'rejected',
                'rejected_at' => now(),
                'rejected_by_user_id' => $actor->id,
                'rejection_reason' => $reason,
            ])->save();

            $this->audit->record('driver.payout_account.rejected', $locked, $actor, $reason,
                before: ['status' => 'pending'],
                after: ['status' => 'rejected', 'label' => $locked->label],
            );

            $driver = Driver::query()->find($locked->driver_id);
            if ($driver !== null) {
                $this->events->notify((int) $driver->user_id, 'driver', [
                    EventBus::translatable('Payout account not accepted'),
                    EventBus::translatable('TastyLife could not confirm :label. Check the details and enter them again.'),
                ], ['label' => $locked->label], ['type' => 'driver.payout_account_rejected']);
            }

            return $locked;
        });
    }

    /**
     * The account a payout goes to now: verified, and past its 24 hours. The
     * newest such one, so a change replaces the old account only once it is
     * both checked and old enough.
     */
    public function inUse(Driver|int $driver, ?CarbonInterface $at = null): ?DriverPayoutAccount
    {
        return DriverPayoutAccount::query()
            ->where('driver_id', $driver instanceof Driver ? $driver->id : $driver)
            ->where('status', 'verified')
            ->where('usable_from', '<=', $at ?? now())
            ->orderByDesc('usable_from')
            ->orderByDesc('id')
            ->first();
    }

    /** A change not yet in use: waiting for review, or verified and still in its 24 hours. */
    public function waiting(Driver $driver): ?DriverPayoutAccount
    {
        $inUse = $this->inUse($driver);

        return DriverPayoutAccount::query()
            ->where('driver_id', $driver->id)
            ->where(fn ($q) => $q->where('status', 'pending')
                ->orWhere(fn ($q) => $q->where('status', 'verified')->where('usable_from', '>', now())))
            ->when($inUse !== null, fn ($q) => $q->whereKeyNot($inUse?->id))
            ->orderByDesc('id')
            ->first();
    }

    /** @return Collection<int, DriverPayoutAccount> every account the driver gave, newest first */
    public function history(Driver $driver): Collection
    {
        return DriverPayoutAccount::query()->where('driver_id', $driver->id)->orderByDesc('id')->get();
    }

    /**
     * The full details, for the administrator who checks them. Every look is
     * in the audit log.
     *
     * @return array<string, string>
     */
    public function reveal(DriverPayoutAccount $account, User $viewer): array
    {
        $this->audit->record('driver.payout_account.viewed', $account, $viewer, after: ['label' => $account->label]);

        return array_map('strval', (array) $account->details);
    }

    /** Where it is in its life, for the driver and the console. */
    public function stateOf(DriverPayoutAccount $account, ?DriverPayoutAccount $inUse): string
    {
        return match (true) {
            $inUse !== null && $account->is($inUse) => 'in_use',
            $account->status === 'verified' && $account->usable_from->isFuture() => 'verified_waiting',
            $account->status === 'verified' => 'superseded',
            default => (string) $account->status,
        };
    }

    private static function mustBePending(DriverPayoutAccount $account): void
    {
        if ($account->status !== 'pending') {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'from' => $account->status,
                'hint' => 'already_reviewed',
            ], __('This payout account has already been reviewed or replaced.'));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: ?string, 2: array<string, string>, 3: string}
     */
    private static function normalise(array $input): array
    {
        $method = (string) ($input['method'] ?? '');
        $holder = trim((string) ($input['holder_name'] ?? ''));

        if ($holder === '' || mb_strlen($holder) > 120) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['holder_name' => [__('Enter the name the account is in.')]]);
        }

        if ($method === 'mobile_money') {
            $network = (string) ($input['network'] ?? '');
            if (! array_key_exists($network, self::NETWORKS)) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['network' => [__('Choose the mobile money network.')]]);
            }

            $phone = PhoneNumber::parse((string) ($input['phone'] ?? ''));

            return [$method, $network, ['phone' => $phone->e164, 'holder_name' => $holder],
                self::NETWORKS[$network].' ••• '.substr($phone->e164, -4)];
        }

        if ($method === 'bank') {
            $bank = trim((string) ($input['bank_name'] ?? ''));
            $number = strtoupper(preg_replace('/[\s-]/', '', (string) ($input['account_number'] ?? '')) ?? '');

            if ($bank === '' || mb_strlen($bank) > 80) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['bank_name' => [__('Enter the name of the bank.')]]);
            }
            if (preg_match('/^[A-Z0-9]{6,34}$/', $number) !== 1) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['account_number' => [__('Enter the account number: 6 to 34 letters and digits.')]]);
            }

            return [$method, null, ['bank_name' => $bank, 'account_number' => $number, 'holder_name' => $holder],
                mb_substr($bank, 0, 40).' ••• '.substr($number, -4)];
        }

        throw DomainException::of(ErrorCode::ValidationFailed, ['method' => [__('Choose mobile money or a bank account.')]]);
    }
}
