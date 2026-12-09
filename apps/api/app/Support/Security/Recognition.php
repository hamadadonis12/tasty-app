<?php

declare(strict_types=1);

namespace App\Support\Security;

/** How well a sign-in attempt's origin is known (KnownSignIns). */
enum Recognition
{
    /** An install or browser this account signed in on. */
    case Device;

    /** The exact address this account signed in from; may be shared under carrier NAT. */
    case Address;

    /** The /24 or /48 of such an address: shared with everyone on that network. */
    case Network;

    case Stranger;
}
