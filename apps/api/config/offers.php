<?php

declare(strict_types=1);

/*
 * Offers restaurants run themselves (restaurant portal, "Offers").
 *
 * require_approval is the starting value only: administrators change it in
 * the console (PUT /admin/offers/settings), stored in platform_settings.
 */
return [
    // When true, a new or changed offer waits for an administrator before
    // customers see it.
    'require_approval' => (bool) env('OFFERS_REQUIRE_APPROVAL', false),
    // Offers one restaurant may have that are not finished (stopped or expired).
    'max_open_per_restaurant' => (int) env('OFFERS_MAX_OPEN_PER_RESTAURANT', 20),
    // The largest percentage an owner may offer, in hundredths of a percent.
    'max_percent_bps' => (int) env('OFFERS_MAX_PERCENT_BPS', 9000),
];
