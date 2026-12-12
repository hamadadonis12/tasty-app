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

    // Photos a customer sent with a problem on an order (package "After
    // ordering"), counted from when the case was closed. Never while it is
    // still open. disputes:prune-photos, daily.
    'dispute_photos_days' => (int) env('RETENTION_DISPUTE_PHOTOS_DAYS', 90),

    /*
     * Driver identity documents (tracker G-71), counted from the review
     * decision. drivers:prune-documents, daily, deletes the file and keeps
     * the row (what was sent, when, and how it was decided).
     *
     * - Rejected or replaced: not needed once the decision is made; kept a
     *   short while so a driver who asks "why?" can be answered.
     * - Approved: kept while it is the document the driver works under.
     *   Deleted once it has expired and stayed expired this long, or this
     *   long after the driver was turned down or their account deleted.
     */
    'driver_documents_rejected_days' => (int) env('RETENTION_DRIVER_DOCUMENTS_REJECTED_DAYS', 30),
    'driver_documents_expired_days' => (int) env('RETENTION_DRIVER_DOCUMENTS_EXPIRED_DAYS', 90),
    'driver_documents_ended_days' => (int) env('RETENTION_DRIVER_DOCUMENTS_ENDED_DAYS', 90),

    // Restaurant papers (close-out A5), the same rules: refused or replaced,
    // expired, and the restaurant closed.
    'restaurant_documents_rejected_days' => (int) env('RETENTION_RESTAURANT_DOCUMENTS_REJECTED_DAYS', 30),
    'restaurant_documents_expired_days' => (int) env('RETENTION_RESTAURANT_DOCUMENTS_EXPIRED_DAYS', 90),
    'restaurant_documents_ended_days' => (int) env('RETENTION_RESTAURANT_DOCUMENTS_ENDED_DAYS', 90),

    // Failed queue jobs, kept for investigation (queue:prune-failed).
    'failed_jobs_hours' => (int) env('RETENTION_FAILED_JOBS_HOURS', 168),

];
