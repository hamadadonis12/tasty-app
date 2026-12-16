<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Application\Accounts\OtpService;
use App\Application\Audit\AuditLogger;
use App\Application\Customers\ReviewerShortNames;
use App\Application\Realtime\EventBus;
use App\Application\Risk\RiskCheckpoints;
use App\Application\Risk\RiskContext;
use App\Application\Risk\RiskRules;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use App\Models\WalletTransfer;
use Illuminate\Support\Facades\DB;

/**
 * Sending money from one TastyLife wallet to another, by phone number
 * (docs/ops/wallet.md).
 *
 * In two steps. prepare() finds the recipient (shown only as "Amani K." and
 * a masked number), checks the switches, the limits and the risk rules, and
 * sends a code to the sender's own phone. confirm() takes the code and moves
 * the money: under the sender's account lock the limits are checked again,
 * so two confirmations at once cannot both pass a daily limit, and the
 * ledger refuses to take more than the balance. Both sides are told. Only an
 * administrator can reverse a transfer, with a reason, on the audit trail.
 */
final class WalletTransfers
{
    public function __construct(
        private readonly WalletLedger $ledger,
        private readonly WalletSettings $settings,
        private readonly WalletNotices $notices,
        private readonly OtpService $otp,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Who a number belongs to, as the sender may see it.
     *
     * @return array{customer: Customer, name: ?string, phone: string}
     */
    public function recipient(Customer $sender, string $phone): array
    {
        $this->settings->require('transfers');

        $parsed = PhoneNumber::tryParse($phone)
            ?? throw DomainException::of(ErrorCode::ValidationFailed, ['phone' => [__('Enter a valid phone number.')]]);

        $recipient = Customer::query()->wherePhone($parsed->e164)
            ->whereNotNull('phone_verified_at')
            ->whereHas('user', fn ($q) => $q->whereNull('suspended_at')->whereNull('account_deleted_at'))
            ->first();

        if ($recipient === null) {
            throw DomainException::of(ErrorCode::NotFound, ['phone' => [__('No TastyLife account uses this number.')]], __('No TastyLife account uses this number.'));
        }

        if ((int) $recipient->id === (int) $sender->id) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['phone' => [__('You cannot send money to yourself.')]]);
        }

        return [
            'customer' => $recipient,
            'name' => ReviewerShortNames::shortName((string) $recipient->getAttribute('first_name'), (string) $recipient->getAttribute('last_name')),
            'phone' => $parsed->masked(),
        ];
    }

    /**
     * Step one: check everything and send the confirmation code.
     *
     * @return array{transfer: WalletTransfer, recipient: array{name: ?string, phone: string}, code: array<string, mixed>}
     */
    public function prepare(Customer $sender, string $phone, int $amount, ?string $note, RiskContext $context): array
    {
        $found = $this->recipient($sender, $phone);
        $recipient = $found['customer'];
        $senderPhone = (string) $sender->getAttribute('phone');

        // A phone or number blocked on the risk page cannot send money.
        app(RiskCheckpoints::class)->check('wallet_transfer', $context, $senderPhone, $sender->user_id === null ? null : (int) $sender->user_id, customerId: (int) $sender->id);

        $this->checkLimits($sender, (int) $recipient->id, $amount);

        if ($this->ledger->balanceFor((int) $sender->id) < $amount) {
            throw DomainException::of(ErrorCode::WalletInsufficientFunds, ['balance_centimes' => $this->ledger->balanceFor((int) $sender->id)]);
        }

        // An earlier attempt still waiting is replaced: one at a time.
        WalletTransfer::query()->where('sender_customer_id', $sender->id)->where('status', WalletTransfer::AWAITING)
            ->update(['status' => WalletTransfer::CANCELLED, 'updated_at' => now()]);

        $transfer = WalletTransfer::query()->create([
            'sender_customer_id' => $sender->id,
            'recipient_customer_id' => $recipient->id,
            'amount_centimes' => $amount,
            'currency' => $this->settings->currency(),
            'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 140),
            'status' => WalletTransfer::AWAITING,
            'expires_at' => now()->addMinutes(max(2, $this->settings->limit('transfer.confirm_minutes'))),
            'ip_hash' => $context->ipHash(),
            'device_label' => $context->installId === null ? null : RiskContext::deviceLabel($context->installId),
        ]);

        $issued = $this->otp->issue(PhoneNumber::parse($senderPhone), OtpPurpose::WalletTransfer, ip: $context->ip, device: $context->installId);

        return [
            'transfer' => $transfer,
            'recipient' => ['name' => $found['name'], 'phone' => $found['phone']],
            'code' => [
                'sent' => $issued['sent'],
                'phone' => PhoneNumber::parse($senderPhone)->masked(),
                'expires_at' => $issued['expires_at'],
                'resend_after' => $issued['resend_after'],
                // Shown only where codes are simulated (local and demo builds).
                'code' => $issued['code'],
            ],
        ];
    }

    /** Step two: the code from the sender's phone moves the money. */
    public function confirm(Customer $sender, string $transferPublicId, string $code, ?string $ip): WalletTransfer
    {
        $this->settings->require('transfers');

        $transfer = WalletTransfer::query()->where('public_id', $transferPublicId)->where('sender_customer_id', $sender->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        // Confirmed already (a retried tap): the same answer.
        if ($transfer->status === WalletTransfer::COMPLETED) {
            return $transfer;
        }

        $this->assertWaiting($transfer);

        try {
            $this->otp->verify(PhoneNumber::parse((string) $sender->getAttribute('phone')), OtpPurpose::WalletTransfer, $code, $ip);
        } catch (DomainException $e) {
            // Counted outside any transaction, so a wrong code is not undone.
            $attempts = $transfer->confirm_attempts + 1;
            $transfer->forceFill([
                'confirm_attempts' => $attempts,
                'status' => $attempts >= max(1, $this->settings->limit('transfer.confirm_attempts')) ? WalletTransfer::CANCELLED : $transfer->status,
            ])->save();

            throw $e;
        }

        $done = DB::transaction(function () use ($transfer, $sender): WalletTransfer {
            $locked = WalletTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === WalletTransfer::COMPLETED) {
                return $locked;
            }

            $this->assertWaiting($locked);
            $this->settings->require('transfers');

            // The sender's account first: confirmations from one sender
            // queue here, so the limits below are counted one at a time.
            $from = $this->ledger->customerAccount((int) $sender->id, $locked->currency);
            WalletAccount::query()->whereKey($from->id)->lockForUpdate()->first();

            $this->checkLimits($sender, $locked->recipient_customer_id, $locked->amount_centimes, $locked->id);

            $to = $this->ledger->customerAccount($locked->recipient_customer_id, $locked->currency);
            $transaction = $this->ledger->post(
                WalletTransaction::TRANSFER,
                'transfer-'.$locked->public_id,
                $locked->currency,
                [[$from, -$locked->amount_centimes], [$to, $locked->amount_centimes]],
                [
                    'transfer_id' => (int) $locked->id,
                    'actor_user_id' => $sender->user_id === null ? null : (int) $sender->user_id,
                    'reason' => $locked->getAttribute('note'),
                ],
                capAccounts: [(int) $to->id],
            );

            $locked->forceFill([
                'status' => WalletTransfer::COMPLETED,
                'confirmed_at' => now(),
                'wallet_transaction_id' => $transaction->id,
            ])->save();

            $this->audit->record('wallet.transfer_sent', $locked, User::query()->find($sender->user_id), null, null, [
                'amount_minor' => $locked->amount_centimes,
                'currency' => $locked->currency,
                'recipient_customer' => Customer::query()->whereKey($locked->recipient_customer_id)->value('public_id'),
            ]);

            // A large one goes on the risk page for a person to look at.
            $review = $this->settings->limit('transfer.review_above_centimes');
            if ($review > 0 && $locked->amount_centimes >= $review) {
                app(RiskRules::class)->flagCustomer('wallet_large_transfer', (int) $sender->id, null, [
                    'transfer' => $locked->public_id,
                    'amount_minor' => $locked->amount_centimes,
                    'currency' => $locked->currency,
                ]);
            }

            return $locked;
        });

        if ($done->wasChanged('status')) {
            $this->tellBoth($done, 'sent');
        }

        return $done;
    }

    public function cancel(Customer $sender, string $transferPublicId): WalletTransfer
    {
        $transfer = WalletTransfer::query()->where('public_id', $transferPublicId)->where('sender_customer_id', $sender->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        if ($transfer->status === WalletTransfer::AWAITING) {
            $transfer->forceFill(['status' => WalletTransfer::CANCELLED])->save();
        }

        return $transfer;
    }

    /**
     * An administrator takes a completed transfer back, with a reason. Refused
     * when the recipient no longer has the money; finance can then adjust by
     * hand with its own reason.
     */
    public function reverse(string $transferPublicId, User $admin, string $reason): WalletTransfer
    {
        $reversed = DB::transaction(function () use ($transferPublicId, $admin, $reason): WalletTransfer {
            $transfer = WalletTransfer::query()->where('public_id', $transferPublicId)->lockForUpdate()->first()
                ?? throw DomainException::of(ErrorCode::NotFound);

            if ($transfer->status !== WalletTransfer::COMPLETED) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['transfer' => [__('Only a completed transfer can be reversed.')]]);
            }

            try {
                $transaction = $this->ledger->post(
                    WalletTransaction::TRANSFER_REVERSAL,
                    'transfer-reversal-'.$transfer->public_id,
                    $transfer->currency,
                    [
                        [$this->ledger->customerAccount($transfer->recipient_customer_id, $transfer->currency), -$transfer->amount_centimes],
                        [$this->ledger->customerAccount($transfer->sender_customer_id, $transfer->currency), $transfer->amount_centimes],
                    ],
                    ['transfer_id' => (int) $transfer->id, 'actor_user_id' => (int) $admin->id, 'reason' => $reason],
                );
            } catch (DomainException $e) {
                if ($e->errorCode === ErrorCode::WalletInsufficientFunds) {
                    throw DomainException::of(ErrorCode::WalletInsufficientFunds, $e->details + [
                        'transfer' => [__('The recipient no longer has this money in their wallet. Adjust by hand instead.')],
                    ], __('The recipient no longer has this money in their wallet. Adjust by hand instead.'));
                }

                throw $e;
            }

            $transfer->forceFill([
                'status' => WalletTransfer::REVERSED,
                'reversal_transaction_id' => $transaction->id,
                'reversed_by' => $admin->id,
                'reversal_reason' => $reason,
                'reversed_at' => now(),
            ])->save();

            $this->audit->record('wallet.transfer_reversed', $transfer, $admin, $reason, ['status' => WalletTransfer::COMPLETED], [
                'status' => WalletTransfer::REVERSED,
                'amount_minor' => $transfer->amount_centimes,
                'currency' => $transfer->currency,
            ]);

            return $transfer;
        });

        $this->tellBoth($reversed, 'reversed');

        return $reversed;
    }

    /** Transfers left waiting past their time are closed (`wallet:expire-transfers`). */
    public function expireStale(): int
    {
        return WalletTransfer::query()->where('status', WalletTransfer::AWAITING)->where('expires_at', '<', now())
            ->update(['status' => WalletTransfer::EXPIRED, 'updated_at' => now()]);
    }

    private function assertWaiting(WalletTransfer $transfer): void
    {
        if ($transfer->status === WalletTransfer::AWAITING && $transfer->expires_at->isPast()) {
            $transfer->forceFill(['status' => WalletTransfer::EXPIRED])->save();
        }

        if ($transfer->status !== WalletTransfer::AWAITING) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'transfer' => [__('This transfer can no longer be confirmed. Start again.')],
                'status' => $transfer->status,
            ]);
        }
    }

    /**
     * The limits on one sender. $exclude leaves out the transfer being
     * confirmed, which prepare() already counted.
     */
    private function checkLimits(Customer $sender, int $recipientId, int $amount, ?int $exclude = null): void
    {
        $limit = fn (string $key): int => $this->settings->limit('transfer.'.$key);
        $refuse = fn (string $which, array $more = []) => throw DomainException::of(ErrorCode::WalletLimitReached, ['limit' => $which] + $more);

        if ($amount < $limit('min_centimes')) {
            $refuse('transfer_min', ['min_centimes' => $limit('min_centimes')]);
        }
        if ($amount > $limit('max_centimes')) {
            $refuse('transfer_max', ['max_centimes' => $limit('max_centimes')]);
        }

        $age = $limit('min_account_age_days');
        if ($age > 0 && $sender->created_at !== null && $sender->created_at->gt(now()->subDays($age))) {
            $refuse('account_too_new', ['min_account_age_days' => $age]);
        }

        $sent = fn () => WalletTransfer::query()->where('sender_customer_id', $sender->id)
            ->whereIn('status', [WalletTransfer::COMPLETED, WalletTransfer::REVERSED])
            ->when($exclude !== null, fn ($q) => $q->whereKeyNot($exclude));

        $hour = (clone $sent())->where('confirmed_at', '>=', now()->subHour())->count();
        if ($hour >= max(1, $limit('hourly_count'))) {
            // Too many, too fast: refused, and on the risk page.
            app(RiskRules::class)->flagCustomer('wallet_velocity', (int) $sender->id, null, [
                'transfers_last_hour' => $hour,
                'max' => $limit('hourly_count'),
            ]);
            $refuse('hourly_count', ['max' => $limit('hourly_count')]);
        }

        $day = (clone $sent())->where('confirmed_at', '>=', now()->subDay());
        if ((clone $day)->count() >= max(1, $limit('daily_count'))) {
            $refuse('daily_count', ['max' => $limit('daily_count')]);
        }

        $recipients = (clone $day)->distinct()->pluck('recipient_customer_id')->map(fn ($id): int => (int) $id)->all();
        if (! in_array($recipientId, $recipients, true) && count($recipients) >= max(1, $limit('daily_recipients'))) {
            $refuse('daily_recipients', ['max' => $limit('daily_recipients')]);
        }

        $daySum = (int) (clone $day)->sum('amount_centimes');
        if ($daySum + $amount > $limit('daily_max_centimes')) {
            $refuse('daily_max', ['max_centimes' => $limit('daily_max_centimes'), 'left_centimes' => max(0, $limit('daily_max_centimes') - $daySum)]);
        }

        $monthSum = (int) (clone $sent())->where('confirmed_at', '>=', now()->subDays(30))->sum('amount_centimes');
        if ($monthSum + $amount > $limit('monthly_max_centimes')) {
            $refuse('monthly_max', ['max_centimes' => $limit('monthly_max_centimes'), 'left_centimes' => max(0, $limit('monthly_max_centimes') - $monthSum)]);
        }
    }

    private function tellBoth(WalletTransfer $transfer, string $what): void
    {
        $currency = $transfer->currency;
        $amount = WalletNotices::money($transfer->amount_centimes, $currency);
        $senderName = $this->shortNameOf($transfer->sender_customer_id) ?? __('A TastyLife customer');
        $recipientName = $this->shortNameOf($transfer->recipient_customer_id) ?? __('a TastyLife customer');

        if ($what === 'sent') {
            $this->notices->tell($transfer->sender_customer_id, [
                EventBus::translatable('Money sent'),
                EventBus::translatable('You sent :amount to :name.'),
            ], ['amount' => $amount, 'name' => $recipientName], 'transfer_sent', $this->ledger->balanceFor($transfer->sender_customer_id, $currency), $currency);
            $this->notices->tell($transfer->recipient_customer_id, [
                EventBus::translatable('Money received'),
                EventBus::translatable(':name sent you :amount.'),
            ], ['amount' => $amount, 'name' => $senderName], 'transfer_received', $this->ledger->balanceFor($transfer->recipient_customer_id, $currency), $currency);

            return;
        }

        foreach ([$transfer->sender_customer_id, $transfer->recipient_customer_id] as $customerId) {
            $this->notices->tell($customerId, [
                EventBus::translatable('Transfer reversed'),
                EventBus::translatable('TastyLife reversed a transfer of :amount. Your wallet balance was corrected.'),
            ], ['amount' => $amount], 'transfer_reversed', $this->ledger->balanceFor($customerId, $currency), $currency);
        }
    }

    private function shortNameOf(int $customerId): ?string
    {
        $customer = Customer::query()->find($customerId, ['id', 'first_name', 'last_name']);

        return $customer === null ? null : ReviewerShortNames::shortName((string) $customer->getAttribute('first_name'), (string) $customer->getAttribute('last_name'));
    }
}
