<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Growth\LoyaltyTiers;
use App\Domain\Orders\OrderStatus;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Dispute;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\SupportCase;
use App\Models\User;
use App\Support\Security\ContactMask;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * One customer, as support sees them (tracker G-129).
 *
 * Their details, whether their login is stopped, their orders at a glance,
 * points and the cases they raised: everything needed to answer "I'm calling
 * about my account" without opening five pages. Reads across modules, which
 * is what Reporting is for; it changes nothing.
 */
final class CustomerProfile
{
    /** Disputes and support cases shown on the page; the full lists have their own pages. */
    private const CASES_SHOWN = 20;

    public function __construct(
        private readonly LoyaltyLedger $loyalty,
        private readonly LoyaltyTiers $tiers,
    ) {}

    /**
     * A row in the search results. The phone number and email are masked
     * (the last four digits; the first letter and the domain): a list shows
     * many people at once, and support needs only enough to tell them apart
     * (NF-169). The full email is on the customer's page; the full phone
     * number behind its "Show number" button.
     *
     * @return array<string, mixed>
     */
    public static function row(Customer $customer): array
    {
        $user = $customer->getRelationValue('user');

        return [
            'id' => $customer->getAttribute('public_id'),
            'name' => $customer->getAttribute('name'),
            'phone' => ContactMask::phone($customer->getAttribute('phone')),
            'email' => ContactMask::email($customer->getAttribute('email')),
            'status' => self::status($user),
            'joined_at' => $customer->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    /**
     * @param  bool  $disputes  whether the reader may see disputes
     * @param  bool  $cases  whether the reader may see support cases
     */
    public function show(Customer $customer, bool $disputes = true, bool $cases = true): array
    {
        $user = $customer->getRelationValue('user');
        $id = (int) $customer->getKey();

        $orders = Order::query()->where('customer_id', $id);
        $spent = (clone $orders)->where('status', OrderStatus::Delivered->value)
            ->selectRaw('currency, count(*) as orders, sum(total_centimes) as total')
            ->groupBy('currency')->orderBy('currency')->get()
            ->map(fn ($r): array => [
                'currency' => (string) $r->getAttribute('currency'),
                'orders' => (int) $r->getAttribute('orders'),
                'total_centimes' => (int) $r->getAttribute('total'),
            ])->values()->all();

        // The full email on this one customer's page only; the controller
        // puts the viewing on the audit trail (NF-169). The phone number
        // stays masked: "Show number" asks for it separately, with its own
        // permission, and every look is audited (ContactRevealController).
        return array_replace(self::row($customer), [
            'email' => $customer->getAttribute('email'),
        ]) + [
            'first_name' => $customer->getAttribute('first_name'),
            'last_name' => $customer->getAttribute('last_name'),
            /**
             * How many other customer accounts give the same email (staging
             * report, S20). Emails are contact details only and not unique
             * on purpose (review L8: "already taken" told anyone whose an
             * address was; customers sign in by phone), so staff are warned
             * here instead: an email sent to this address reaches all of
             * them, and it says nothing about who the account belongs to.
             */
            'email_shared_with' => self::sameEmailCount($customer),
            'phone_verified' => $customer->getAttribute('phone_verified_at') !== null,
            'account' => $user instanceof User ? [
                // The login, for suspending or reinstating it through the
                // account actions every other account uses (NF-006).
                'id' => $user->getAttribute('public_id'),
                // Deleted by the customer (NF-166): no account action applies.
                'deleted' => $user->isDeleted(),
                'deleted_at' => $user->getAttribute('account_deleted_at')?->toIso8601String(),
                'suspended' => $user->isSuspended(),
                'suspended_reason' => $user->getAttribute('suspended_reason'),
                'suspended_at' => $user->getAttribute('suspended_at')?->toIso8601String(),
                'last_login_at' => $user->getAttribute('last_login_at')?->toIso8601String(),
            ] : null,
            'saved_addresses' => CustomerAddress::query()->where('customer_id', $id)->count(),
            'notifications' => [
                'order_updates' => (bool) $customer->getAttribute('notify_order_updates'),
                'offers' => (bool) $customer->getAttribute('notify_offers'),
            ],
            'orders' => [
                'total' => (clone $orders)->count(),
                'delivered' => (clone $orders)->where('status', OrderStatus::Delivered->value)->count(),
                'cancelled' => (clone $orders)->where('status', OrderStatus::Cancelled->value)->count(),
                'last_placed_at' => (clone $orders)->latest('id')->first(['created_at'])?->getAttribute('created_at')?->toIso8601String(),
                // Never summed across currencies (audit G-122).
                'spent' => $spent,
            ],
            'loyalty' => [
                'balance' => $this->loyalty->balanceFor($customer),
                'tier' => $this->tiers->tierFor($customer)['name'],
                'goodwill_last_30_days' => (int) LoyaltyEntry::query()->where('customer_id', $id)
                    ->where('reason', 'goodwill')->where('occurred_at', '>=', now()->subDays(30))->sum('points'),
                'goodwill_max_per_grant' => (int) config('growth.goodwill.max_points_per_grant', 50000),
                'goodwill_max_per_30_days' => (int) config('growth.goodwill.max_points_per_30_days', 100000),
            ],
            // Only for readers allowed on those pages (review L1); null otherwise.
            'disputes' => $disputes ? $this->disputes($id) : null,
            'support_cases' => $cases ? $this->supportCases($customer) : null,
        ];
    }

    /**
     * The points ledger, newest first, with who gave what and why.
     */
    public function ledger(Customer $customer, int $perPage): LengthAwarePaginator
    {
        $page = LoyaltyEntry::query()
            ->where('customer_id', $customer->getKey())
            ->with(['order:id,public_id,reference'])
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate($perPage);

        $actors = User::query()->whereIn('id', collect($page->items())->pluck('actor_id')->filter()->unique()->all())
            ->pluck('name', 'id')->all();

        $page->setCollection($page->getCollection()->map(fn (LoyaltyEntry $e): array => [
            'id' => $e->getAttribute('public_id'),
            'reason' => $e->getAttribute('reason'),
            'points' => (int) $e->getAttribute('points'),
            // Staff see the note as written, including a goodwill reason -
            // except a note the system wrote as a code, which is given as
            // note_code for the console to word (PR #60 review).
            'note' => self::noteCode($e) === null ? $e->getAttribute('note') : null,
            /**
             * A note written by the system, as a code: `item_taken_off` (points
             * given back because an item was taken off the order). Null for a
             * note a person wrote.
             *
             * @var 'item_taken_off'|null
             */
            'note_code' => self::noteCode($e),
            /**
             * Why support gave goodwill points (plan S5); null on other lines
             * and on goodwill given before the reason was recorded.
             *
             * @var 'late_order'|'missing_item'|'wrong_item'|'quality'|'other'|null
             */
            'goodwill_reason' => $e->getAttribute('goodwill_reason'),
            'order_id' => $e->getRelationValue('order')?->getAttribute('public_id'),
            'order_reference' => $e->getRelationValue('order')?->getAttribute('reference'),
            'by' => $actors[(int) $e->getAttribute('actor_id')] ?? null,
            'occurred_at' => $e->getAttribute('occurred_at')?->toIso8601String(),
        ]));

        return $page;
    }

    /** The code of a note the system wrote, or null for one a person wrote. */
    private static function noteCode(LoyaltyEntry $entry): ?string
    {
        return $entry->getAttribute('note') === LoyaltyLedger::PARTIAL_RETURN_NOTE ? LoyaltyLedger::PARTIAL_RETURN_NOTE : null;
    }

    /** @return list<array<string, mixed>> */
    private function disputes(int $customerId): array
    {
        return Dispute::query()
            ->whereHas('order', fn ($q) => $q->where('customer_id', $customerId))
            ->with('order:id,public_id,reference')
            ->orderByDesc('id')->limit(self::CASES_SHOWN)->get()
            ->map(fn (Dispute $d): array => [
                'id' => $d->getAttribute('public_id'),
                'order_reference' => $d->getRelationValue('order')?->getAttribute('reference'),
                'opened_by' => $d->getAttribute('opened_by_party'),
                'reason_code' => $d->getAttribute('reason_code'),
                'status' => $d->getAttribute('status'),
                'opened_at' => $d->getAttribute('created_at')?->toIso8601String(),
            ])->values()->all();
    }

    /**
     * Cases they raised themselves, and cases about their orders.
     *
     * @return list<array<string, mixed>>
     */
    private function supportCases(Customer $customer): array
    {
        $userId = $customer->getAttribute('user_id');

        return SupportCase::query()
            ->where(fn ($q) => $q
                ->whereHas('order', fn ($o) => $o->where('customer_id', $customer->getKey()))
                ->when($userId !== null, fn ($q) => $q->orWhere('requester_id', $userId)))
            ->with('order:id,public_id,reference')
            ->orderByDesc('id')->limit(self::CASES_SHOWN)->get()
            ->map(fn (SupportCase $c): array => [
                'id' => $c->getAttribute('public_id'),
                'reference' => $c->getAttribute('reference'),
                'topic_code' => $c->getAttribute('topic_code'),
                'priority' => $c->getAttribute('priority'),
                'status' => $c->getAttribute('status'),
                'order_reference' => $c->getRelationValue('order')?->getAttribute('reference'),
                'opened_at' => $c->getAttribute('opened_at')?->toIso8601String(),
            ])->values()->all();
    }

    /**
     * active | suspended | deleted: the customer deleted their account (it is
     * marked so, NF-166), or no login is left at all.
     */
    private static function status(mixed $user): string
    {
        if (! $user instanceof User || $user->isDeleted()) {
            return 'deleted';
        }

        return $user->isSuspended() ? 'suspended' : 'active';
    }

    /** Other customers with the same email, by lower-case comparison. */
    private static function sameEmailCount(Customer $customer): int
    {
        $email = trim((string) $customer->getAttribute('email'));

        if ($email === '') {
            return 0;
        }

        return Customer::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->whereKeyNot($customer->getKey())->count();
    }
}
