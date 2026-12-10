<?php

/*
 * Validation messages in Lingala (tracker G-49).
 *
 * No Lingala wording yet: drafting rule messages without a native speaker
 * would put guesses in front of customers. Until one is reviewed, every
 * rule and field name is the French one, written out here rather than left
 * to the translator's fallback, so a Lingala request gets French whichever
 * way it reaches the validator (a queued job, a console command, a request
 * whose fallback was never set).
 *
 * To translate: put the reviewed Lingala messages in the array below, with
 * the same keys as fr/validation.php. Anything left out stays French.
 */
return array_replace_recursive(require __DIR__.'/../fr/validation.php', [
    // 'required' => '...',
    // 'attributes' => ['password' => '...'],
]);
