<?php

declare(strict_types=1);

namespace App\Application\Handover;

use App\Application\Audit\AuditLogger;
use App\Application\Deliveries\DeliveryProofs;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Earnings\EarningsLedger;
use App\Application\Risk\RiskRules;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\HandoverAttempt;
use App\Models\HandoverCode;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Customer handover verification.
 *
 * This replaces the old on-device check, where the Driver app compared the
 * entered digits against a constant compiled into the binary. The rules now:
 *
 *   - the backend generates the code
 *   - only an Argon2id hash is stored
 *   - no driver-reachable endpoint ever returns or compares the plaintext
 *   - the submitted value is never written to a log or an attempt row
 *   - attempts are limited, and the lock is auditable
 *
 * The plaintext is returned exactly once, from issue(), to whoever is putting
 * it in front of the customer. After that it is unrecoverable.
 */
final class HandoverService
{
    public function __construct(
        private readonly DeliveryStateMachine $stages,
        private readonly EarningsLedger $earnings,
        private readonly AuditLogger $audit,
        private readonly DeliveryProofs $proofs,
    ) {}

    /**
     * Generate the code for a delivery and return the plaintext once.
     *
     * The return value must be handed to the customer and then dropped. It is
     * deliberately not stored anywhere in the returned array's lifetime beyond
     * the caller, and never logged.
     */
    public function issue(Delivery $delivery): string
    {
        $length = (int) config('handover.code_length');
        $max = (10 ** $length) - 1;

        // random_int, not rand or mt_rand: this is a credential, and a
        // predictable one is no better than the constant it replaces.
        $code = str_pad((string) random_int(0, $max), $length, '0', STR_PAD_LEFT);

        // The failed-guess counter and any lock carry over to the new code.
        // Resetting them let someone guess five times, ask the customer for a
        // new code, and guess five more, for ever (audit G-149). Only an
        // administrator lifts a lock (unlock() below).
        HandoverCode::updateOrCreate(
            ['delivery_id' => $delivery->id],
            [
                'code_hash' => Hash::make($code),
                'algo' => 'argon2id',
                'expires_at' => now()->addMinutes((int) config('handover.ttl_minutes')),
                'verified_at' => null,
            ],
        );

        return $code;
    }

    /**
     * Check a code the driver typed in, and complete the delivery if it matches.
     *
     * Failures are committed before the exception is raised, deliberately.
     *
     * The obvious shape - do everything in one transaction and throw on a bad
     * code - rolls back the attempt row, the failed-attempt counter and the
     * lock audit along with it. The limit then never accumulates and the
     * security trail is empty exactly when someone is guessing. So the
     * evaluation commits what it learned, and only then does the caller hear
     * about it.
     */
    public function verify(Delivery $delivery, Driver $driver, string $submitted, ?int $cashCollected = null): Delivery
    {
        // A photo first, where one is required (feature #41): checked before
        // the code, so a missing photo never spends one of the attempts.
        $this->requirePhoto($delivery, $driver);

        // The cash the driver confirmed taking, when the app sends it (report
        // D3): checked before the code too, so a slip never costs a try.
        $this->requireCashConfirmed($delivery, $driver, $cashCollected);

        $outcome = DB::transaction(fn (): array => $this->evaluate($delivery, $driver, $submitted));

        if ($outcome['result'] !== 'success') {
            // Written outside the evaluation transaction only for the audit
            // row; the attempt and counter were already committed above.
            if ($outcome['locked_now']) {
                $this->audit->record(
                    action: 'handover.locked',
                    subject: $delivery,
                    actor: $driver->user,
                    reason: 'handover_locked_max_attempts',
                );
            }

            // Many wrong codes across deliveries is someone guessing (G-118).
            if ($outcome['code'] === ErrorCode::HandoverCodeInvalid || $outcome['code'] === ErrorCode::HandoverLocked) {
                app(RiskRules::class)->handoverFailed($driver);
            }

            throw DomainException::of($outcome['code'], $outcome['details'], $outcome['message']);
        }

        if ($outcome['already_delivered']) {
            return $delivery->fresh();
        }

        return DB::transaction(function () use ($delivery, $driver): Delivery {
            $current = $delivery->fresh();

            // Move to Handover first so completion always follows the same
            // path, whether the driver tapped through Arrived or not.
            if ($current->stage === DeliveryStage::Arrived) {
                $this->stages->advance($current, DeliveryStage::Handover, $driver);
                $current = $current->fresh();
            }

            $completed = $this->stages->completeAfterHandover($current, $driver);

            $this->recordCashAndEarnings($completed, $driver);

            return $completed->fresh();
        });
    }

    /**
     * The cash taken at the door and the driver's pay, once, for a completed
     * delivery. Shared by the customer's code and an administrator's "Mark
     * delivered" (report R5), so both close an order the same way.
     */
    private function recordCashAndEarnings(Delivery $completed, Driver $driver): ?Order
    {
        /*
         * An unpaid order was paid in cash at the door (audit G-109):
         * recorded against the driver who collected it, once. Decided
         * from the way to pay and a succeeded payment, never a pending
         * one, so a cash order is never closed with nothing recorded
         * (review F2). A tip the customer chose at checkout was collected
         * with it (tracker #54); it is the driver's, so it is in what was
         * collected but not in the cash held for TastyLife, and the
         * earnings below mark it as already in their hand.
         */
        $order = Order::query()->whereKey($completed->order_id)->lockForUpdate()->first();
        // What the driver holds for TastyLife is the order total only;
        // what they took at the door also has the customer's tip, which
        // is theirs (review of PR #52, B2).
        $cash = $order?->cashToCollect() ?? 0;
        if ($order !== null && $order->getAttribute('cash_collected_at') === null && self::cashDue($order) > 0) {
            $order->forceFill([
                'cash_collected_centimes' => self::cashDue($order),
                'cash_collected_at' => now(),
                'cash_collected_by_driver_id' => $driver->id,
                'cash_collected_by' => 'driver',
            ])->save();

            // The driver now holds it for TastyLife, until it is handed
            // in or set against their statement (review F4).
            app(DriverCash::class)->collected($driver->id, (int) $order->id, $cash, (string) ($order->getAttribute('currency') ?? 'CDF'));
        }

        // Guarded by a unique index on (delivery_id, kind), so a retried
        // completion cannot pay twice. Pays the trip and any tip.
        $this->earnings->recordFor($completed->setRelation('order', $order));

        return $order;
    }

    /**
     * Leave the order at the door, as the customer asked (feature #41).
     *
     * The one completion without the customer's code, so it is narrow: the
     * customer asked for it at checkout, there is nothing left to pay (cash
     * must be handed over), the driver is at the address, and a photo of
     * the order at the door has been uploaded. The customer sees the photo
     * on their order. Audited.
     */
    public function leaveAtDoor(Delivery $delivery, Driver $driver): Delivery
    {
        return DB::transaction(function () use ($delivery, $driver): Delivery {
            $current = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();

            if ($current->driver_id !== $driver->id) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            $stage = $current->getAttribute('stage');

            if ($stage === DeliveryStage::Delivered) {
                return $current;
            }

            if (! $stage instanceof DeliveryStage || ! in_array($stage, [DeliveryStage::Arrived, DeliveryStage::Handover], true)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $stage instanceof DeliveryStage ? $stage->value : (string) $stage,
                    'to' => DeliveryStage::Delivered->value,
                    'hint' => __('Tell TastyLife you have arrived before leaving the order at the door.'),
                ]);
            }

            $order = Order::query()->whereKey($current->order_id)->lockForUpdate()->firstOrFail();

            // Nothing may be left to collect, by the same cash rule as the
            // hand-over (review F2, and B5 of the PR #52 review).
            if (! (bool) $order->getAttribute('leave_at_door')
                || self::cashDue($order) > 0
                || $order->isAwaitingPayment()) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'hint' => __('This order must be handed to the customer with their code.'),
                ]);
            }

            if (! $this->proofs->hasPhoto($current)) {
                throw DomainException::of(ErrorCode::ProofPhotoRequired, [
                    'hint' => 'left_at_door',
                ], __('Take a photo of the order at the door first.'));
            }

            if ($stage === DeliveryStage::Arrived) {
                $this->stages->advance($current, DeliveryStage::Handover, $driver);
            }

            $completed = $this->stages->completeAfterHandover($current->fresh() ?? $current, $driver);
            $completed->forceFill(['left_at_door' => true])->save();

            $this->earnings->recordFor($completed->setRelation('order', $order));

            $login = $driver->getRelationValue('user') ?? $driver->user()->first();
            $this->audit->record(
                action: 'delivery.left_at_door',
                subject: $completed,
                actor: $login instanceof User ? $login : null,
            );

            return $completed->fresh() ?? $completed;
        });
    }

    /**
     * The driver's "Collected X FC" must match what the order asks for (D3).
     *
     * Optional for older apps, which send nothing. An app that sends an
     * amount for an order with nothing to collect, or the wrong amount, is
     * told so plainly; nothing is counted against the code.
     */
    private function requireCashConfirmed(Delivery $delivery, Driver $driver, ?int $cashCollected): void
    {
        if ($cashCollected === null) {
            return;
        }

        $current = $delivery->fresh() ?? $delivery;
        if ($current->driver_id !== $driver->id || $current->getAttribute('stage') === DeliveryStage::Delivered) {
            return;
        }

        $order = Order::query()->find($current->order_id);
        $due = $order instanceof Order ? self::cashDue($order) : 0;

        if ($cashCollected !== $due) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'cash_collected_centimes' => [__('The amount collected does not match what this order asks for. Check it with the customer.')],
                'cash_due_centimes' => $due,
            ]);
        }
    }

    /**
     * An administrator marks the delivery delivered (staging report R5):
     * the food arrived but the handover could not be confirmed in the app.
     * Cash on delivery is recorded as taken by the driver, as at a normal
     * handover, and the driver is paid for the trip. Audited with the
     * reason by the state machine.
     */
    public function completeByOperations(Delivery $delivery, User $actor, string $reason): Delivery
    {
        return DB::transaction(function () use ($delivery, $actor, $reason): Delivery {
            $completed = $this->stages->completeByOperations($delivery, $actor, $reason);
            $driver = $completed->driver_id === null ? null : Driver::query()->find($completed->driver_id);

            if ($driver instanceof Driver) {
                $this->recordCashAndEarnings($completed, $driver);
            }

            return $completed->fresh() ?? $completed;
        });
    }

    private function requirePhoto(Delivery $delivery, Driver $driver): void
    {
        $current = $delivery->fresh() ?? $delivery;

        if ($current->driver_id !== $driver->id || $current->getAttribute('stage') === DeliveryStage::Delivered) {
            return;
        }

        if ($this->proofs->isRequired($current) && ! $this->proofs->hasPhoto($current)) {
            throw DomainException::of(ErrorCode::ProofPhotoRequired, ['hint' => 'proof_photo_required']);
        }
    }

    /**
     * The cash a driver takes at the door for an order not paid online: its
     * total and the tip chosen at checkout (tracker #54). Kept here, not
     * asked of Ordering, because the handover is Fulfilment's.
     */
    public static function cashDue(Order $order): int
    {
        // Nothing for a prepaid order or one paid online (review F2). A cash
        // order whose total points covered still owes its tip in cash.
        if (! $order->paysInCash()) {
            return 0;
        }

        $tip = $order->getAttribute('tip_source') === 'checkout' ? (int) $order->getAttribute('tip_centimes') : 0;

        // A wallet part larger than the food also covered some of the tip.
        $walletOverFood = max(0, $order->walletPaid() - (int) $order->getAttribute('total_centimes'));

        return $order->cashToCollect() + max(0, $tip - $walletOverFood);
    }

    /**
     * Decide the outcome and record it. Never throws.
     *
     * @return array{result: string, code: ?ErrorCode, details: array, locked_now: bool, already_delivered: bool, message: ?string}
     */
    private function evaluate(Delivery $delivery, Driver $driver, string $submitted): array
    {
        $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();

        if ($delivery->driver_id !== $driver->id) {
            return $this->failure(ErrorCode::NotFound);
        }

        // Already done. A retried request returns the same delivery rather
        // than a second completion or a confusing error.
        if ($delivery->stage === DeliveryStage::Delivered) {
            return [
                'result' => 'success', 'code' => null, 'details' => [],
                'locked_now' => false, 'already_delivered' => true, 'message' => null,
            ];
        }

        if (! in_array($delivery->stage, [DeliveryStage::Arrived, DeliveryStage::Handover], true)) {
            return $this->failure(ErrorCode::InvalidStageTransition, [
                'from' => $delivery->stage->value,
                'to' => DeliveryStage::Delivered->value,
                'allowed' => [],
            ]);
        }

        $record = HandoverCode::where('delivery_id', $delivery->id)->lockForUpdate()->first();

        /*
         * The customer has not opened their code yet (staging report D2).
         *
         * This used to answer "0 tries left", so the driver app showed the
         * counter falling from 5 to 0 after one wrong code - and then the
         * right code, opened a moment later, went through. Nothing can be
         * guessed while there is no code, so nothing is counted: the driver
         * is told what to ask for and keeps every try.
         */
        if ($record === null) {
            return $this->failure(
                ErrorCode::HandoverCodeInvalid,
                ['attempts_remaining' => (int) config('handover.max_attempts'), 'hint' => 'code_not_shown_yet'],
                message: __('The customer has not opened their code yet. Ask them to tap “Show my code” in the TastyLife app.'),
            );
        }

        if ($record->isLocked()) {
            $this->logAttempt($delivery, $driver, 'locked');

            return $this->failure(ErrorCode::HandoverLocked);
        }

        if ($record->isExpired()) {
            $this->logAttempt($delivery, $driver, 'expired');

            return $this->failure(ErrorCode::HandoverCodeInvalid, [
                'attempts_remaining' => $record->attemptsRemaining(),
                'hint' => 'code_expired',
            ], message: __('This code has expired. Ask the customer to show a new one.'));
        }

        // Hash::check, never a string comparison, and never against a value
        // the app was sent. The driver's device has no way to learn the
        // expected code.
        if (! Hash::check($submitted, $record->code_hash)) {
            $record->increment('failed_attempts');
            $record->refresh();

            $lockedNow = $record->failed_attempts >= (int) config('handover.max_attempts');

            if ($lockedNow) {
                $record->forceFill(['locked_at' => now()])->save();
            }

            $this->logAttempt($delivery, $driver, $lockedNow ? 'locked' : 'invalid');

            $left = $record->attemptsRemaining();

            return $this->failure(
                $lockedNow ? ErrorCode::HandoverLocked : ErrorCode::HandoverCodeInvalid,
                ['attempts_remaining' => $left],
                $lockedNow,
                $lockedNow ? null : trans_choice('That code is not correct. :count try left.|That code is not correct. :count tries left.', $left, ['count' => $left]),
            );
        }

        $record->forceFill(['verified_at' => now()])->save();
        $this->logAttempt($delivery, $driver, 'success');

        return [
            'result' => 'success', 'code' => null, 'details' => [],
            'locked_now' => false, 'already_delivered' => false, 'message' => null,
        ];
    }

    private function failure(ErrorCode $code, array $details = [], bool $lockedNow = false, ?string $message = null): array
    {
        return [
            'result' => 'failed',
            'code' => $code,
            'details' => $details,
            'locked_now' => $lockedNow,
            'already_delivered' => false,
            'message' => $message,
        ];
    }

    /**
     * Lift a lock. Administrative, and audited by the caller.
     */
    public function unlock(Delivery $delivery): void
    {
        HandoverCode::where('delivery_id', $delivery->id)
            ->update(['locked_at' => null, 'failed_attempts' => 0]);
    }

    /**
     * Records that an attempt happened and how it ended.
     *
     * Deliberately does not take the submitted value. Storing the digits
     * someone typed would recreate the leak the hashing removes, and a
     * near-miss is still most of a four-digit secret.
     */
    private function logAttempt(Delivery $delivery, Driver $driver, string $result): void
    {
        HandoverAttempt::create([
            'delivery_id' => $delivery->id,
            'driver_id' => $driver->id,
            'result' => $result,
            'ip_address' => request()->ip(),
            'attempted_at' => now(),
        ]);
    }
}
