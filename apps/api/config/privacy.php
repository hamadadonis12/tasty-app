<?php

declare(strict_types=1);

/*
 * Personal data held encrypted in the database (tracker G-71,
 * docs/ops/data-protection.md).
 *
 * Phone numbers and delivery addresses are encrypted with APP_KEY. A phone
 * number must still be found by value (sign-in, codes, "is this number
 * taken?", support search), so beside each encrypted number sits a keyed
 * fingerprint of it: the same number always gives the same fingerprint,
 * and without this key nobody can work back from the fingerprint to the
 * number. It is a different key from APP_KEY on purpose: the two are
 * rotated separately, and one leaking does not give away the other.
 */
return [

    // "base64:" followed by 32 random bytes:
    // echo "base64:$(openssl rand -base64 32)". Required in production;
    // local, testing and staging derive one from APP_KEY when it is unset.
    'blind_index_key' => env('BLIND_INDEX_KEY'),

    // The key being retired during a rotation (docs/ops/secrets.md). Lookups
    // try both until `php artisan privacy:encrypt-contacts --rotate` has
    // recomputed every fingerprint with the new key.
    'blind_index_previous_key' => env('BLIND_INDEX_PREVIOUS_KEY'),

];
