<?php

declare(strict_types=1);

namespace App\Application\Notifications;

/**
 * Who a marketing campaign reaches (close-out: marketing and push).
 *
 * The same arrangement as BroadcastAudience: Notifications owns campaigns,
 * the inbox and the phones, but not customers, orders or loyalty points, and
 * may not read them (docs/architecture/service-boundaries.md). Reporting,
 * which may read every module, answers (App\Application\Reporting\
 * CampaignRecipients, bound in AppServiceProvider).
 *
 * Everyone returned has a login that is not suspended and has agreed to
 * offers (customers.notify_offers, the app's "Offers and news" switch).
 * Order updates are a separate setting and never count as agreement.
 *
 * $rules are SegmentRules::normalise()d.
 */
interface CampaignAudience
{
    /**
     * @param  array<string, mixed>  $rules
     * @return array{people: int, with_app: int}
     */
    public function count(array $rules): array;

    /**
     * The next people, by login id, after $afterUserId.
     *
     * @param  array<string, mixed>  $rules
     * @return list<int>
     */
    public function userIds(array $rules, int $afterUserId, int $limit): array;

    /**
     * Of these logins, the ones that may still receive marketing now (agreed
     * to offers, not suspended). Asked again before a held-back message goes.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public function stillReachable(array $userIds): array;

    /**
     * What a message needs to know about each person.
     *
     * @param  list<int>  $userIds
     * @return array<int, array{customer_id: int, first_name: string, timezone: string, phone: ?string}>
     */
    public function profiles(array $userIds): array;

    /**
     * People an automated campaign should write to now, with the key of what
     * triggered it (one message per key): a bag left $delay minutes ago, a
     * first order delivered, no order for $delay days, a birthday today.
     *
     * @param  'abandoned_bag'|'first_order'|'win_back'|'birthday'  $trigger
     * @param  array<string, mixed>  $rules
     * @return list<array{user_id: int, key: string}>
     */
    public function triggered(string $trigger, int $delay, array $rules, int $limit): array;

    /**
     * The customer login with this phone number (E.164), for the test list.
     */
    public function userIdForPhone(string $phone): ?int;
}
