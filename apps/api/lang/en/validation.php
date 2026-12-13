<?php

declare(strict_types=1);

/*
 * English additions to the framework's validation messages, which stay the
 * base (this file is merged over them).
 *
 * Percentages are stored in hundredths of a percent ("bps"), so the
 * framework's own sentence read "The percent bps field must not be greater
 * than 10000" for an offer of 150% (staging report, finding 12). These say
 * it the way the screens show it. French: lang/fr/validation.php.
 */
return [
    'custom' => [
        'percent_bps' => [
            'max' => 'The percentage cannot be more than 100%.',
            'min' => 'The percentage is too low.',
            'integer' => 'Enter the percentage as a number.',
            'required_if' => 'Enter the percentage.',
        ],
        'commission_bps' => [
            'max' => 'The commission cannot be more than 100%.',
            'min' => 'The commission cannot be below 0%.',
            'integer' => 'Enter the commission as a number.',
        ],
        'restaurant_share_bps' => [
            'max' => 'The restaurant’s share must be less than 100%.',
            'min' => 'The restaurant’s share must be more than 0%.',
            'integer' => 'Enter the restaurant’s share as a number.',
            'required_if' => 'Enter the restaurant’s share.',
        ],
    ],

    'attributes' => [
        'percent_bps' => 'percentage',
        'commission_bps' => 'commission',
        'restaurant_share_bps' => 'restaurant’s share',
        'amount_minor' => 'amount',
        'max_discount_minor' => 'largest discount',
        'min_subtotal_minor' => 'smallest order',
    ],
];
