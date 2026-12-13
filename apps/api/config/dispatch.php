<?php

declare(strict_types=1);

/**
 * Dispatch tuning.
 *
 * Every value here is configuration rather than a constant, so the operational
 * team can retune dispatch without a deploy. The reasoning behind the defaults
 * - in particular the H3 resolution - is in
 * docs/architecture/h3-dispatch.md.
 */
return [

    'h3' => [
        /*
         * Resolution 8: ring 1 spans ~1.4 km and ring 2 ~2.3 km, which maps
         * almost exactly onto a realistic Kinshasa pickup radius. Verified
         * against the real library: a point 600 m from the Gombe branch lands
         * at grid distance 1, and Gombe to Limete is 11.
         */
        'resolution' => (int) env('DISPATCH_H3_RESOLUTION', 8),

        /*
         * Explicit path to the H3 shared library.
         *
         * Null lets the bindings find their own bundled build, which works on
         * a developer machine. Container images should set it, because a
         * silently missing library is a 503 on every dispatch request and the
         * default search path differs between base images.
         *
         *   Debian/Ubuntu: /usr/local/lib/libh3.so
         *   Alpine:        /usr/lib/libh3.so
         *   macOS (brew):  /opt/homebrew/opt/h3/lib/libh3.dylib
         */
        'library_path' => env('H3_LIBRARY_PATH'),
    ],

    /*
     * Ring expansion. The search starts at the branch cell and widens until it
     * has enough candidates or runs out of rings. It never widens to the whole
     * city: beyond max_ring the attempt is recorded as no_drivers_available
     * and retried, because a driver 8 km away through Kinshasa traffic is not
     * a usable answer.
     */
    'max_ring' => (int) env('DISPATCH_MAX_RING', 4),
    'min_candidates' => (int) env('DISPATCH_MIN_CANDIDATES', 3),

    /*
     * A driver whose last fix is older than this is not dispatchable. They may
     * be in a tunnel, have lost signal, or have force-quit the app - in every
     * case the position is a guess, and dispatching on a guess strands an
     * order.
     */
    'location_ttl_seconds' => (int) env('DISPATCH_LOCATION_TTL_SECONDS', 90),

    // A driver with no position for this long, and nothing to carry, is set
    // offline by drivers:offline-when-silent (audit NF-044).
    'offline_after_silent_minutes' => (int) env('DISPATCH_OFFLINE_AFTER_SILENT_MINUTES', 10),

    /*
     * A driver holding a delivery is left online while their phone is in a
     * dead spot - but not for ever (staging report R1: drivers showed
     * "Online" 12 to 14 hours after their last position, tied to deliveries
     * stuck for days). After this many silent minutes they are set offline
     * too; the delivery itself is escalated by deliveries:escalate.
     */
    'offline_after_silent_with_delivery_minutes' => (int) env('DISPATCH_OFFLINE_AFTER_SILENT_WITH_DELIVERY_MINUTES', 60),

    /*
     * deliveries:escalate (report P3, bug 6). A ready order with no driver
     * after no_driver_alert_minutes, and a delivery with no step for
     * stuck_alert_minutes, are handed to operations: shown under "Needs
     * help" in the admin console and sent to the alerts channel.
     */
    'no_driver_alert_minutes' => (int) env('DISPATCH_NO_DRIVER_ALERT_MINUTES', 5),
    'stuck_alert_minutes' => (int) env('DISPATCH_STUCK_ALERT_MINUTES', 30),

    /*
     * Fixes too vague, or too far from the last one to have been travelled,
     * are kept as history but do not move the driver (audit G-151). Dispatch
     * offered orders on the strength of a fix 2 km wide, or one that jumped
     * across the city in a second.
     */
    'location_max_accuracy_m' => (int) env('DISPATCH_LOCATION_MAX_ACCURACY_M', 300),
    'location_max_speed_kmh' => (float) env('DISPATCH_LOCATION_MAX_SPEED_KMH', 150),
    // A fix dated further ahead than this is refused and not kept; a phone
    // clock a little fast is pulled back to now instead.
    'location_future_tolerance_seconds' => (int) env('DISPATCH_LOCATION_FUTURE_TOLERANCE_SECONDS', 120),

    /*
     * Where a driver has to be to say "at the restaurant", "picked up" or
     * "arrived" (audit G-150). Without it a driver could tap through to
     * "picked up" from anywhere and receive the customer's name and address.
     * Generous on purpose: GPS in a dense block is not precise, and a refusal
     * here holds up a real delivery. An operator can still reassign.
     */
    'stage_location_check' => (bool) env('DISPATCH_STAGE_LOCATION_CHECK', true),
    'stage_check_radius_m' => (int) env('DISPATCH_STAGE_CHECK_RADIUS_M', 750),
    'stage_location_ttl_seconds' => (int) env('DISPATCH_STAGE_LOCATION_TTL_SECONDS', 300),

    /*
     * There is deliberately no "start dispatch before the food is ready"
     * setting (audit NF-047). One existed and nothing read it, so it promised
     * behaviour the system did not have. Dispatch starts at Ready.
     */

    /*
     * How long a driver has to answer an offer. The backend owns this deadline
     * absolutely: it is sent to the app as an absolute timestamp, and the app
     * can only render the remainder.
     */
    'offer_ttl_seconds' => (int) env('DISPATCH_OFFER_TTL_SECONDS', 45),

    /*
     * A second chance after a missed offer.
     *
     * An offer that expires was missed, not refused - the phone was in a
     * pocket, the rider was in traffic. Treating it like a decline meant that
     * where only one driver was near, one missed buzz left the order waiting
     * for an admin. The same driver is asked again once this long has passed
     * since the miss, up to expired_retry_max_turns times in all. A decline is
     * still final.
     */
    'expired_retry_after_seconds' => (int) env('DISPATCH_EXPIRED_RETRY_AFTER_SECONDS', 120),
    'expired_retry_max_turns' => (int) env('DISPATCH_EXPIRED_RETRY_MAX_TURNS', 3),

    /*
     * How many drivers are offered the same delivery at once.
     *
     * 1 is sequential best-first offering: the top-ranked driver gets first
     * refusal and is not made to race. Above 1 the offer broadcasts and the
     * first acceptance wins, which is what an operator wants at peak when a
     * sequential walk burns 45 seconds per declining driver.
     *
     * Either way exactly one acceptance can succeed - that is enforced by the
     * partial unique index on dispatch_offers, not by this number.
     */
    'broadcast_count' => (int) env('DISPATCH_BROADCAST_COUNT', 1),

    /*
     * Ranking weights, lowest score wins.
     *
     *   pickup   - H3 grid distance from the driver to the branch
     *   eta      - lateness against the kitchen, not raw speed: arriving ten
     *              minutes before the food is ready is not better than
     *              arriving as it is ready
     *   fairness - lifts drivers who have been idle longest
     */
    'weights' => [
        'pickup' => (float) env('DISPATCH_WEIGHT_PICKUP', 1.0),
        'eta' => (float) env('DISPATCH_WEIGHT_ETA', 0.5),
        'fairness' => (float) env('DISPATCH_WEIGHT_FAIRNESS', 0.1),
    ],

    /*
     * Ceiling on the fairness credit, in minutes.
     *
     * Without a cap the term is unbounded, and it quietly stops being a
     * tie-breaker: at weight 0.1 an uncapped 45-minute wait is worth 4.5
     * rings, which is further than the entire search radius. A driver who had
     * been parked all morning would be pulled across the city past someone
     * standing outside the restaurant - worse for the customer, worse for the
     * food, and worse for the driver who then eats the travel time.
     *
     * Capped at 15 the maximum credit is 1.5 rings, roughly 2 km: enough that
     * among comparable candidates the longest wait wins, never enough to
     * overturn a materially closer driver.
     */
    'fairness_cap_minutes' => (float) env('DISPATCH_FAIRNESS_CAP_MINUTES', 15),

    /*
     * Demo route estimation. H3 grid distance x average edge length x a detour
     * factor, divided by an assumed speed. Results carry estimator: "h3-grid"
     * so no surface presents them as road routing.
     */
    'route_estimator' => [
        'speed_kmh' => (float) env('ROUTE_ESTIMATOR_SPEED_KMH', 18),
        'detour_factor' => (float) env('ROUTE_ESTIMATOR_DETOUR_FACTOR', 1.4),
    ],

    /*
     * Start dispatch when the kitchen marks an order ready.
     *
     * Off only for a demo that wants an operator to press the button. With it
     * off, a ready order waits in the admin console's "waiting for a driver"
     * queue until somebody does.
     */
    'auto_dispatch' => (bool) env('DISPATCH_AUTO', true),

    /*
     * A ready order that no driver has taken after this many minutes is
     * cancelled, and the customer is told why (audit G-134). 0 turns it off.
     */
    'starved_cancel_after_minutes' => (int) env('DISPATCH_STARVED_CANCEL_AFTER_MINUTES', 45),

    /*
     * Documents that expire and that a driver needs to work (audit G-121).
     * When the approved one runs out the driver is taken out of dispatch
     * until a renewal is approved.
     */
    'expiring_documents' => ['licence', 'insurance'],

    /*
     * What a driver is paid for a delivery (audit G-175): a flat base, so a
     * short hop is still worth taking, plus an amount per hexagon ring of the
     * drop-off leg. One place, read by dispatch and by the earnings ledger.
     */
    'payout' => [
        'base_centimes' => (int) env('DISPATCH_PAYOUT_BASE_CENTIMES', 150000),
        'per_ring_centimes' => (int) env('DISPATCH_PAYOUT_PER_RING_CENTIMES', 40000),
    ],
    /*
     * Grouped deliveries (tracker G-124, #59), switched on per city in the
     * console (feature "grouped-deliveries"). A driver who has not yet
     * collected an order may be offered a second one from the same branch,
     * or one at most `max_branch_rings` away, going the same way, when the
     * first customer waits at most `max_extra_minutes` longer for it.
     */
    'grouping' => [
        'max_extra_minutes' => (int) env('DISPATCH_GROUP_MAX_EXTRA_MINUTES', 8),
        'max_branch_rings' => (int) env('DISPATCH_GROUP_MAX_BRANCH_RINGS', 1),
        // The two drop-offs, seen from the second branch, at most this far apart in direction.
        'max_bearing_degrees' => (int) env('DISPATCH_GROUP_MAX_BEARING_DEGREES', 45),
        // Time at the second restaurant and the first door, on top of travel.
        'handling_minutes' => (int) env('DISPATCH_GROUP_HANDLING_MINUTES', 2),
    ],

    /*
     * Cash limit (enterprise gaps B2). A driver holding more cash for
     * TastyLife than the limit is offered no orders paid in cash until they
     * hand some in; orders paid by mobile money still come. Amounts are in
     * the city's currency, minor units (centimes). Each city can set its own
     * in the admin console (Cities); these apply where a city sets none.
     * No limit at all when neither is set: the owner decides the amounts.
     * The warning comes first, at `warning_minor`, or at `warning_percent`
     * of the limit when no warning amount is set.
     */
    'cash_limit' => [
        'limit_minor' => env('DISPATCH_CASH_LIMIT_MINOR') === null ? null : (int) env('DISPATCH_CASH_LIMIT_MINOR'),
        'warning_minor' => env('DISPATCH_CASH_WARNING_MINOR') === null ? null : (int) env('DISPATCH_CASH_WARNING_MINOR'),
        'warning_percent' => (int) env('DISPATCH_CASH_WARNING_PERCENT', 80),
    ],

    /*
     * The demand map in the driver app (enterprise gaps B2): where orders are
     * being collected now and usually at this hour. Counted per hexagon at
     * `resolution` (7: about 5 km² each, a neighbourhood), from deliveries
     * started in the last `recent_minutes`, and the same hour of the last
     * `history_weeks` weeks. A hexagon is shown only with at least
     * `min_orders` orders, so no single order can be picked out. Worked out
     * once per city every `refresh_seconds` and kept in the cache.
     */
    'heatmap' => [
        'resolution' => (int) env('DISPATCH_HEATMAP_RESOLUTION', 7),
        'recent_minutes' => (int) env('DISPATCH_HEATMAP_RECENT_MINUTES', 60),
        'history_weeks' => (int) env('DISPATCH_HEATMAP_HISTORY_WEEKS', 4),
        'min_orders' => (int) env('DISPATCH_HEATMAP_MIN_ORDERS', 3),
        'refresh_seconds' => (int) env('DISPATCH_HEATMAP_REFRESH_SECONDS', 180),
    ],

    /*
     * Acceptance rate shown to the driver (enterprise gaps B2): offers they
     * accepted out of the offers they answered or let run out, over this
     * many days. Offers another driver took first are not counted.
     */
    'acceptance_rate_days' => (int) env('DISPATCH_ACCEPTANCE_RATE_DAYS', 7),
];
