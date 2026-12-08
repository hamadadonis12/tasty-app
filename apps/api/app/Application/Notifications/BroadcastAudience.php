<?php

declare(strict_types=1);

namespace App\Application\Notifications;

/**
 * Who a message to many people reaches (tracker G-127, #51).
 *
 * Notifications owns sending, the inbox and the phones; it does not own
 * customers, drivers or where they order, and may not read them
 * (docs/architecture/service-boundaries.md). So it asks through this port.
 * The answer comes from Reporting, which may read every module
 * (App\Application\Reporting\BroadcastRecipients, bound in
 * AppServiceProvider). When Notifications leaves the monolith this becomes
 * a call to that read model.
 *
 * Everyone returned must be reachable today: a login that is not
 * suspended; for "offers", only customers who turned offers on.
 */
interface BroadcastAudience
{
    /**
     * @param  'customers'|'drivers'  $audience
     * @param  'offers'|'service'  $kind
     * @return array{people: int, with_app: int} with_app: people with a phone that can receive pushes
     */
    public function count(string $audience, string $kind, ?int $cityId): array;

    /**
     * The next people, by login id, after $afterUserId.
     *
     * @param  'customers'|'drivers'  $audience
     * @param  'offers'|'service'  $kind
     * @return list<int> login (users.id) ids, ascending
     */
    public function userIds(string $audience, string $kind, ?int $cityId, int $afterUserId, int $limit): array;
}
