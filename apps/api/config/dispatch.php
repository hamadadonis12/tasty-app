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

    /*
     * Dispatch may start this long before the kitchen marks the order ready,
     * so the driver arrives as the food does rather than after it.
     */
    'prep_window_minutes' => (int) env('DISPATCH_PREP_WINDOW_MINUTES', 10),

    /*
     * How long a driver has to answer an offer. The backend owns this deadline
     * absolutely: it is sent to the app as an absolute timestamp, and the app
     * can only render the remainder.
     */
    'offer_ttl_seconds' => (int) env('DISPATCH_OFFER_TTL_SECONDS', 45),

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
        'fairness' => (float) env('DISPATCH_WEIGHT_FAIRNESS', 0.25),
    ],

    /*
     * Demo route estimation. H3 grid distance x average edge length x a detour
     * factor, divided by an assumed speed. Results carry estimator: "h3-grid"
     * so no surface presents them as road routing.
     */
    'route_estimator' => [
        'speed_kmh' => (float) env('ROUTE_ESTIMATOR_SPEED_KMH', 18),
        'detour_factor' => (float) env('ROUTE_ESTIMATOR_DETOUR_FACTOR', 1.4),
    ],
];
