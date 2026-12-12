<?php

declare(strict_types=1);

/**
 * Order pricing.
 *
 * Every value is in centimes CDF and is applied server-side. Nothing the app
 * sends decides what a customer pays.
 */
return [
    /*
     * Delivery fee: a flat base plus a distance component.
     *
     * Distance is H3 ring count, so the fee is approximate in the same way
     * every other estimate here is. It is the number the customer is charged;
     * it is simply not derived from road distance.
     */
    'delivery_fee_base_centimes' => (int) env('ORDER_DELIVERY_FEE_BASE_CENTIMES', 150000),
    'delivery_fee_per_ring_centimes' => (int) env('ORDER_DELIVERY_FEE_PER_RING_CENTIMES', 50000),

    /*
     * Limits for branches nobody has drawn a delivery zone for (audit NF-025).
     *
     * Without them an unzoned branch was orderable from anywhere on Earth,
     * and the fee grew with the distance with no ceiling - a wrong pin gave a
     * huge fee or an order no driver could carry. 15 rings at the default
     * resolution is roughly 12 km.
     */
    'unzoned_max_rings' => (int) env('ORDER_UNZONED_MAX_RINGS', 15),
    'delivery_fee_max_centimes' => (int) env('ORDER_DELIVERY_FEE_MAX_CENTIMES', 900000),

    /*
     * A typical bag, in Congolese franc centimes (20 000 FC), used only to
     * rank offers on the customer app's Offers screen: "5 000 FC off" counts
     * as 25% of this, so it can be put beside "20% off". Never charged.
     */
    'offers_reference_basket_centimes' => (int) env('ORDER_OFFERS_REFERENCE_BASKET_CENTIMES', 2000000),

    /*
     * How long a placed order stays idempotent.
     *
     * Long enough to cover a retry on a bad connection and a customer tapping
     * again after the app appeared to hang; short enough that a genuine second
     * order half an hour later is a second order.
     */
    'idempotency_window_minutes' => (int) env('ORDER_IDEMPOTENCY_WINDOW_MINUTES', 10),

    /*
     * How many orders one customer may have on the way at the same time.
     *
     * Several at once, as on other delivery apps (breakfast for the office
     * and lunch for home). Beyond this the next order is refused with
     * ORDER_ALREADY_ACTIVE, and the price check says so before Confirm.
     * Orders for later do not count until they go to the restaurant.
     */
    'max_active_per_customer' => (int) env('ORDER_MAX_ACTIVE_PER_CUSTOMER', 3),

    /*
     * An order the restaurant has not accepted within this many minutes is
     * cancelled automatically and the customer's points are returned.
     */
    'accept_within_minutes' => (int) env('ORDER_ACCEPT_WITHIN_MINUTES', 15),

    /*
     * How long a checkout price holds (audit G-119). Placing the order with
     * the quote's id inside this time charges exactly the quoted fees and
     * tax; after it, the customer is shown the new total first.
     */
    'quote_lock_minutes' => (int) env('ORDER_QUOTE_LOCK_MINUTES', 10),

    /*
     * Busy-time delivery fee (tracker G-124, #59). The rules themselves are
     * set by administrators; this is only how old a demand reading may be
     * before it no longer counts (dispatch measures it every minute).
     */
    'busy_fee' => [
        'demand_max_age_seconds' => (int) env('BUSY_FEE_DEMAND_MAX_AGE_SECONDS', 180),
    ],

    /*
     * Failed deliveries (audit G-131).
     *
     * A driver may report "customer not reachable" only after waiting this
     * long at the door, so a customer who is on their way down is not given
     * up on. What the driver does with the food is a business rule:
     * "return" takes it back to the restaurant, "discard" lets the driver
     * dispose of it. Operations can still decide otherwise afterwards.
     */
    'failed_delivery_wait_minutes' => (int) env('ORDER_FAILED_DELIVERY_WAIT_MINUTES', 10),
    'failed_delivery_food_rule' => env('ORDER_FAILED_DELIVERY_FOOD_RULE', 'return'),

    /*
     * The money orders are taken in (tracker RM-22).
     *
     * Francs only until currency rules exist: the payment providers, the
     * settlements and the loyalty ledger all count in francs. A restaurant
     * that prices in another currency can still be browsed and quoted, but
     * an order in that money is refused with CURRENCY_NOT_ACCEPTED rather
     * than taken and settled as if it were francs. Comma-separated codes.
     */
    'accepted_currencies' => array_values(array_filter(array_map(
        'trim',
        explode(',', strtoupper((string) env('ORDER_ACCEPTED_CURRENCIES', 'CDF'))),
    ))),

    /*
     * A very late order (HungerStation plan S4). Once the end of its arrival
     * window is more than grace_minutes behind and the driver has not picked
     * it up, the customer may cancel it for a full refund. Picked up, they
     * are offered a support case instead.
     *
     * The window comes from the delivery's arrival estimate. Before there is
     * one (the kitchen is still cooking, no driver yet), the order counts as
     * promised promise_minutes_without_estimate after it reached the
     * restaurant.
     */
    'late_cancel' => [
        'enabled' => (bool) env('ORDER_LATE_CANCEL_ENABLED', true),
        'grace_minutes' => (int) env('ORDER_LATE_CANCEL_GRACE_MINUTES', 20),
        'promise_minutes_without_estimate' => (int) env('ORDER_LATE_CANCEL_PROMISE_MINUTES', 60),
    ],

    // Busy mode: the most extra minutes a kitchen can add, and for how long.
    'busy_max_extra_minutes' => 90,
    'busy_max_hours' => 12,

    /*
     * Orders for later (tracker G-124).
     *
     * The customer picks a slot of slot_minutes, at least preparation plus
     * travel (plus the dispatch buffer) ahead and at most max_days_ahead
     * days ahead, inside the branch's opening hours. The scheduler releases
     * the order to the restaurant at the slot minus preparation time, travel
     * estimate and buffer. An order the scheduler could not release within
     * late_release_cancel_minutes after its slot (scheduler down, branch
     * closed at release) is cancelled rather than cooked hours late.
     */
    'scheduling' => [
        'enabled' => (bool) env('ORDER_SCHEDULING_ENABLED', true),
        'slot_minutes' => (int) env('ORDER_SCHEDULING_SLOT_MINUTES', 15),
        'max_days_ahead' => (int) env('ORDER_SCHEDULING_MAX_DAYS_AHEAD', 3),
        // Time for dispatch to find a driver and get them to the kitchen.
        'dispatch_buffer_minutes' => (int) env('ORDER_SCHEDULING_DISPATCH_BUFFER_MINUTES', 10),
        // Scheduled orders one customer may have waiting at once.
        'max_waiting_per_customer' => (int) env('ORDER_SCHEDULING_MAX_WAITING', 3),
        // Orders one branch takes for the same slot, so a popular time does
        // not send a kitchen a rush all at once (0: no limit).
        'max_per_slot' => (int) env('ORDER_SCHEDULING_MAX_PER_SLOT', 5),
        'late_release_cancel_minutes' => (int) env('ORDER_SCHEDULING_LATE_CANCEL_MINUTES', 60),
    ],

    /*
     * Tips for drivers (tracker #54), in minor units of each currency.
     *
     * The whole tip goes to the driver. The customer picks a preset or types
     * an amount up to max_minor; a tip may be added after delivery for
     * after_delivery_hours (paid by mobile money, as the driver has left).
     */
    'tips' => [
        'enabled' => (bool) env('ORDER_TIPS_ENABLED', true),
        'after_delivery_hours' => (int) env('ORDER_TIPS_AFTER_DELIVERY_HOURS', 24),
        'currencies' => [
            'CDF' => ['presets' => [50000, 100000, 200000], 'max_minor' => (int) env('ORDER_TIPS_MAX_CDF', 5000000)],
            'USD' => ['presets' => [100, 200, 500], 'max_minor' => (int) env('ORDER_TIPS_MAX_USD', 2000)],
        ],
    ],
];
