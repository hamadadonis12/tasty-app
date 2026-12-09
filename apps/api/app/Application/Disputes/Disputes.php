<?php

declare(strict_types=1);

namespace App\Application\Disputes;

use App\Application\Audit\AuditLogger;
use App\Application\Support\SupportCases;
use App\Domain\Disputes\DisputeReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Dispute;
use App\Models\DisputeEvent;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Disputes on an order and how they are resolved (audit G-123).
 *
 * A customer or the restaurant opens one; TastyLife staff investigate and
 * resolve or reject it. Every step - opening, comments, assignment, each
 * status change and the resolution - is written to the dispute's own trail
 * and to the audit log, in the same transaction as the change.
 *
 * Resolving with money creates a settlement adjustment, so the restaurant's
 * next statement carries it. A refund to the customer is recorded, not paid:
 * there is no payment provider, so a mobile-money payment is flagged as
 * needing a refund for finance to handle.
 */
final class Disputes
{
    /** How long after an order a dispute can be opened. */
    public const WINDOW_DAYS = 30;

    public const RESOLUTIONS = ['refund_customer', 'credit_restaurant', 'no_action'];

    /** @var array<string, list<string>> */
    private const NEXT = [
        'open' => ['investigating', 'resolved', 'rejected'],
        'investigating' => ['resolved', 'rejected'],
        'resolved' => [],
        'rejected' => [],
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function open(Order $order, string $party, User $opener, string $reason, ?string $description): Dispute
    {
        if (! in_array($order->status, [OrderStatus::Delivered, OrderStatus::Cancelled], true)) {
            throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'order_in_progress'],
                __('A dispute can be opened once the order has been delivered or cancelled.'));
        }

        $placed = $order->placed_at ?? $order->created_at;
        if ($placed !== null && $placed->lt(now()->subDays(self::WINDOW_DAYS))) {
            throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'too_late'],
                __('Disputes can be opened up to :days days after the order.', ['days' => self::WINDOW_DAYS]));
        }

        if (! in_array($reason, DisputeReason::forParty($party), true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reason_code' => [__('Choose a reason from the list.')]]);
        }

        try {
            return DB::transaction(function () use ($order, $party, $opener, $reason, $description): Dispute {
                $dispute = Dispute::create([
                    'order_id' => $order->id,
                    'opened_by_party' => $party,
                    'opened_by' => $opener->id,
                    'reason_code' => $reason,
                    'description' => $description === null ? null : trim($description),
                    'status' => 'open',
                    'currency' => $order->currency ?? 'CDF',
                ]);

                $this->event($dispute, 'opened', null, 'open', $party, $opener, $description);
                $this->audit->record('dispute.opened', $dispute, $opener, null, null, ['order' => $order->reference, 'reason' => $reason, 'party' => $party]);

                app(SupportCases::class)->openForDispute($dispute, $order, $opener);

                return $dispute;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'already_open'],
                    __('There is already an open dispute on this order.'));
            }

            throw $e;
        }
    }

    /**
     * Add a note. An internal one (administrators only) is never shown to
     * the restaurant (review L5).
     */
    public function comment(Dispute $dispute, string $party, User $actor, string $note, bool $internal = false): DisputeEvent
    {
        if (in_array($dispute->getAttribute('status'), ['resolved', 'rejected'], true)) {
            throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'closed'], __('This dispute is closed.'));
        }

        return $this->event($dispute, 'commented', null, null, $party, $actor, $note, $internal && $party === 'admin');
    }

    public function assign(Dispute $dispute, ?User $assignee, User $actor): Dispute
    {
        return DB::transaction(function () use ($dispute, $assignee, $actor): Dispute {
            $before = $dispute->getAttribute('assigned_to');
            $dispute->forceFill(['assigned_to' => $assignee?->id])->save();
            $this->event($dispute, 'assigned', null, null, 'admin', $actor, $assignee?->getAttribute('name'));
            $this->audit->record('dispute.assigned', $dispute, $actor, null, ['assigned_to' => $before], ['assigned_to' => $assignee?->id]);

            return $dispute;
        });
    }

    /**
     * Move a dispute on. Resolving needs a resolution; one with money needs
     * an amount, which cannot exceed what the order cost.
     */
    public function transition(Dispute $dispute, string $to, User $actor, ?string $resolution = null, ?int $amount = null, ?string $note = null): Dispute
    {
        return DB::transaction(function () use ($dispute, $to, $actor, $resolution, $amount, $note): Dispute {
            /** @var Dispute $locked */
            $locked = Dispute::whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();
            $from = (string) $locked->getAttribute('status');

            if (! in_array($to, self::NEXT[$from] ?? [], true)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, ['from' => $from, 'to' => $to]);
            }

            $order = Order::findOrFail($locked->getAttribute('order_id'));

            if ($to === 'resolved') {
                if (! in_array($resolution, self::RESOLUTIONS, true)) {
                    throw DomainException::of(ErrorCode::ValidationFailed, ['resolution_code' => [__('Choose how the dispute was resolved.')]]);
                }

                $needsMoney = $resolution !== 'no_action';
                if ($needsMoney && ($amount === null || $amount <= 0 || $amount > (int) $order->total_centimes)) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        'resolution_amount_minor' => [__('Enter an amount above zero and no more than the order total.')],
                    ]);
                }

                $locked->forceFill([
                    'resolution_code' => $resolution,
                    'resolution_amount_minor' => $needsMoney ? $amount : null,
                    'resolved_by' => $actor->id,
                    'resolved_at' => now(),
                ]);

                if ($needsMoney) {
                    $this->settle($locked, $order, (string) $resolution, (int) $amount, $actor, $note);
                }
            }

            if ($to === 'rejected') {
                $locked->forceFill(['resolved_by' => $actor->id, 'resolved_at' => now()]);
            }

            $locked->forceFill(['status' => $to])->save();

            $this->event($locked, $to === 'investigating' ? 'investigating' : $to, $from, $to, 'admin', $actor, $note);
            $this->audit->record('dispute.'.$to, $locked, $actor, $note, ['status' => $from], [
                'status' => $to, 'resolution_code' => $locked->getAttribute('resolution_code'),
                'resolution_amount_minor' => $locked->getAttribute('resolution_amount_minor'),
            ]);

            if (in_array($to, ['resolved', 'rejected'], true)) {
                app(SupportCases::class)->resolveForDispute($locked, $actor);
            }

            return $locked;
        });
    }

    /**
     * The money side of a resolution, as records.
     */
    private function settle(Dispute $dispute, Order $order, string $resolution, int $amount, User $actor, ?string $note): void
    {
        $restaurantId = (int) Branch::withTrashed()->whereKey($order->branch_id)->value('restaurant_id');

        SettlementAdjustment::create([
            'party_type' => 'restaurant',
            'restaurant_id' => $restaurantId,
            'currency' => $order->currency ?? 'CDF',
            // A refund the restaurant is responsible for is taken from what
            // it is owed; a credit is added to it.
            'amount_minor' => $resolution === 'refund_customer' ? -$amount : $amount,
            'reason_code' => $resolution === 'refund_customer' ? 'dispute_refund' : 'dispute_credit',
            'note' => $note,
            'order_id' => $order->id,
            'dispute_id' => $dispute->getKey(),
            'created_by' => $actor->id,
        ]);

        if ($resolution === 'refund_customer') {
            $paid = Payment::where('order_id', $order->id)
                ->where('purpose', Payment::FOR_ORDER)
                ->where('status', PaymentStatus::Succeeded)
                ->whereNull('refund_required_at')
                ->orderByDesc('id')
                ->first();

            $paid?->forceFill(['refund_required_at' => now()])->save();
        }
    }

    private function event(Dispute $dispute, string $action, ?string $from, ?string $to, string $party, ?User $actor, ?string $note, bool $internal = false): DisputeEvent
    {
        return DisputeEvent::create([
            'dispute_id' => $dispute->getKey(),
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'actor_party' => $party,
            'actor_id' => $actor?->id,
            'note' => $note === null || trim($note) === '' ? null : trim($note),
            'internal' => $internal,
            'occurred_at' => now(),
        ]);
    }
}
