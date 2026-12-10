<?php

declare(strict_types=1);

namespace App\Events;

/**
 * An event one module sends another in place of a direct call (tracker
 * G-181, G-97).
 *
 * Unlike OrderBecameReady and TipConfirmed, these are not held until the
 * commit: they run inside the sender's transaction, so a listener that fails
 * rolls the sender's change back too, just as the direct call did. Listeners
 * are registered in one place, in the order they run
 * (AppServiceProvider::registerModuleListeners).
 */
interface ModuleEvent {}
