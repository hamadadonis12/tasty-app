<?php

declare(strict_types=1);

namespace App\Domain\Providers;

/**
 * Looks up the addresses a host name points at (tracker G-126).
 *
 * A seam so partner webhooks can resolve a host once, check every address,
 * and connect to exactly the address that was checked - and so tests can
 * say what a name resolves to without a DNS server.
 */
interface HostResolver
{
    /** @return list<string> IPv4 and IPv6 addresses; empty when the name does not resolve */
    public function resolve(string $host): array;
}
