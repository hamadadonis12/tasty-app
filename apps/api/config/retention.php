<?php

declare(strict_types=1);

/*
 * How long operational records are kept (audit NF-058).
 *
 * These rows explain how a delivery went - who was asked, why nobody was
 * found, how many handover codes were tried - and are useful while someone
 * might still ask about it. After that they only grow. `model:prune` runs
 * daily (routes/console.php) and removes rows older than these numbers of
 * days, and only for deliveries that are finished. See docs/ops/data-retention.md.
 */
return [

    // Driver offers that were answered, lapsed or withdrawn. An open offer
    // is never removed.
    'dispatch_offers_days' => (int) env('RETENTION_DISPATCH_OFFERS_DAYS', 90),

    // Dispatch runs and, with them, the reasons each driver was passed over.
    'dispatch_attempts_days' => (int) env('RETENTION_DISPATCH_ATTEMPTS_DAYS', 90),

    // Handover code attempts. They carry the driver's IP address.
    'handover_attempts_days' => (int) env('RETENTION_HANDOVER_ATTEMPTS_DAYS', 90),

    // Proof-of-delivery photos (missing feature #41), counted from the end
    // of the delivery. A photo on an order with an open dispute is kept until
    // the dispute is closed. deliveries:prune-proof-photos, daily.
    'delivery_proof_photos_days' => (int) env('RETENTION_DELIVERY_PROOF_PHOTOS_DAYS', 90),

    // Failed queue jobs, kept for investigation (queue:prune-failed).
    'failed_jobs_hours' => (int) env('RETENTION_FAILED_JOBS_HOURS', 168),

];
