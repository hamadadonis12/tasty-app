<?php

declare(strict_types=1);

/*
 * How passwords and one-time codes are hashed.
 *
 * Argon2id by default (owner's security review, tracker G-71): it is the
 * current recommendation for passwords, and costs an attacker memory as well
 * as time. Accounts made before the change keep their bcrypt hash until the
 * next sign-in, when it is replaced with an Argon2id one (LoginController);
 * until then bcrypt hashes are still checked - hence `verify` off, which
 * lets a hasher check a hash made by the other.
 *
 * Tests use bcrypt with 4 rounds (phpunit.xml) so they stay fast.
 */
return [

    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => (int) env('BCRYPT_ROUNDS', 12),
        'verify' => (bool) env('HASH_VERIFY', false),
        'limit' => env('BCRYPT_LIMIT', null),
    ],

    // OWASP's minimum for Argon2id is 19 MiB, 2 passes; this is more. About
    // 60 ms per sign-in on the production server.
    'argon' => [
        'memory' => (int) env('ARGON_MEMORY', 65536),
        'threads' => (int) env('ARGON_THREADS', 1),
        'time' => (int) env('ARGON_TIME', 4),
        'verify' => (bool) env('HASH_VERIFY', false),
    ],

    'rehash_on_login' => true,

];
