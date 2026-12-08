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
     * How long a placed order stays idempotent.
     *
     * Long enough to cover a retry on a bad connection and a customer tapping
     * again after the app appeared to hang; short enough that a genuine second
     * order half an hour later is a second order.
     */
    'idempotency_window_minutes' => (int) env('ORDER_IDEMPOTENCY_WINDOW_MINUTES', 10),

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

    // Busy mode: the most extra minutes a kitchen can add, and for how long.
    'busy_max_extra_minutes' => 90,
    'busy_max_hours' => 12,
];
