<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Audit\AuditLogger;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Events\DomainEvents;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\DriverKycEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Driver verification decisions.
 *
 * This is a manual review workflow: an administrator looks at the uploaded
 * documents and decides. It is not identity verification - nothing here checks
 * a document against an issuing authority, and a convincing forgery would pass.
 * That limitation is recorded in docs/qa/backend-blockers.md rather than
 * papered over, because "KYC approved" reads as a much stronger claim than
 * this workflow actually supports.
 */
final class KycService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DomainEvents $domainEvents,
    ) {}

    public function decide(Driver $driver, KycStatus $to, User $actor, ?string $reason = null): Driver
    {
        $reason = $reason === null ? null : trim($reason);

        // Rejection and suspension take something away, so the person on the
        // other end is owed a recorded reason - and so is whoever reviews the
        // decision later.
        if ($to->requiresReason() && ($reason === null || $reason === '')) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                // One sentence per decision: splicing the status in read "a
                // reason is required to rejected a driver", and could not be
                // translated at all.
                'reason' => [match ($to->value) {
                    'rejected' => __('A reason is required to reject a driver.'),
                    'suspended' => __('A reason is required to suspend a driver.'),
                    default => __('A reason is required for this decision.'),
                }],
            ]);
        }

        return DB::transaction(function () use ($driver, $to, $actor, $reason): Driver {
            $driver = Driver::whereKey($driver->id)->lockForUpdate()->firstOrFail();
            /** @var KycStatus $from */
            $from = $driver->kyc_status;

            if ($from === $to) {
                return $driver;
            }

            if (! $from->canMoveTo($to)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'hint' => __('A rejected driver has to send new documents and be checked again before they can be approved.'),
                    'from' => $from->value,
                    'allowed' => array_map(fn (KycStatus $s): string => $s->value, $from->allowedNext()),
                ]);
            }

            /*
             * Nobody is approved unseen (audits AP-02, G-157): approval needs
             * at least one identity document on file. And a decision marks the
             * documents waiting for review as reviewed (audit NF-038).
             */
            $waiting = DriverDocument::where('driver_id', $driver->id)->where('status', 'pending');

            // A rejected or replaced document does not count (audit G-157).
            if ($to === KycStatus::Approved && ! DriverDocument::where('driver_id', $driver->id)->whereIn('status', ['pending', 'approved'])->exists()) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'decision' => [__('A driver cannot be approved before they upload an identity document.')],
                ]);
            }

            if (in_array($to, [KycStatus::Approved, KycStatus::Rejected], true)) {
                (clone $waiting)->update([
                    'status' => $to === KycStatus::Approved ? 'approved' : 'rejected',
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => now(),
                ]);
            }

            $driver->forceFill([
                'kyc_status' => $to,
                'kyc_reason' => $reason,
                'kyc_decided_at' => now(),
                'kyc_decided_by' => $actor->id,
            ])->save();

            /*
             * Losing approval takes the driver off the road immediately.
             *
             * Leaving them online would keep them in the dispatch pool - the
             * eligibility check would reject them, but they would sit there
             * believing they were working and wondering why no offers came.
             */
            if (! $to->permitsWork()) {
                $driver->forceFill(['availability' => 'offline', 'idle_since' => null])->save();

                // Nobody keeps being asked to deliver for us (audit NF-040).
                DispatchOffer::where('driver_id', $driver->id)
                    ->where('status', 'offered')
                    ->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);
            }

            DriverKycEvent::create([
                'driver_id' => $driver->id,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'actor_id' => $actor->id,
                'reason' => $reason,
                'occurred_at' => now(),
            ]);

            // Other systems hear of it in the same transaction (audit G-87).
            $this->domainEvents->driverKycStatusChanged($driver, $from->value, $to->value, $actor);

            // In the same transaction as the decision, so an un-audited KYC
            // change is not representable.
            $this->audit->record(
                action: 'driver.kyc.'.$to->value,
                subject: $driver,
                actor: $actor,
                reason: $reason,
                before: ['kyc_status' => $from->value],
                after: ['kyc_status' => $to->value],
            );

            /*
             * The delivery they hold (audit NF-040).
             *
             * Before pickup it goes to another driver at once. Once they are
             * carrying the food it cannot be taken back from here, so the
             * decision stands but is loudly flagged for the admin to
             * follow up by phone.
             */
            if (! $to->permitsWork()) {
                // Every delivery they hold: two when carried together (G-124).
                foreach ($driver->liveDeliveries()->get() as $live) {
                    /** @var DeliveryStage $stage */
                    $stage = $live->stage;

                    if ($stage->hasCustomerOrder()) {
                        $this->audit->record(
                            action: 'driver.suspended_with_food',
                            subject: $live,
                            actor: $actor,
                            reason: $reason,
                        );
                        Log::warning('A driver lost approval while carrying an order.', [
                            'driver_id' => $driver->id, 'delivery_id' => $live->id,
                        ]);
                    } else {
                        app(DeliveryStateMachine::class)->reassign(
                            $live,
                            $actor,
                            __('The driver is no longer approved: :reason', ['reason' => (string) $reason]),
                        );
                    }
                }
            }

            return $driver->fresh();
        });
    }
}
