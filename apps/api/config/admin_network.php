<?php

declare(strict_types=1);

/*
 * Who may use the admin console, by network address (docs/ops/admin-vpn.md).
 *
 * Caddy lets the fixed addresses and the VPN straight in and asks the API
 * about everyone else; the API checks again on every admin route. Only the
 * admin console: the restaurant portal, the apps and the rest of the API are
 * not limited by address.
 */
return [

    /*
     * The office and other fixed addresses: single addresses or ranges,
     * separated by spaces or commas - the same ADMIN_ALLOWED_IPS Caddy reads.
     * Empty means the check is off (anyone), as on a laptop; the server's
     * compose file always sets it, and deploy/release.sh refuses a
     * production release without a decision.
     */
    'fixed' => env('ADMIN_ALLOWED_IPS', ''),

    // The admin VPN's addresses (ADMIN_VPN_RANGE): always allowed.
    'vpn_range' => env('ADMIN_VPN_RANGE', ''),

    // How long the list of added addresses is kept in the cache. Every
    // change clears it at once; this is only a safety net.
    'cache_seconds' => 300,

    // "Request access": the emailed link works this many minutes, and a
    // confirmed request waits this many hours for a decision.
    'link_minutes' => 15,
    'request_hours' => 24,

    // An address added in the console may cover at most this many addresses
    // (IPv4 /16, IPv6 /32). Wider ranges are a server setting, on purpose.
    'widest_prefix' => ['ipv4' => 16, 'ipv6' => 32],
];
