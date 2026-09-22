# Phase 6 — TastyLife Admin portal

`apps/admin`, keeping the existing Next.js 16 scaffold. Desktop-first
operations console.

**Below 900 px it shows a supported-device message** — permitted by §12 and
the deliberate opposite of the Owner portal. At 900 px and above it is fully
responsive and keyboard accessible.

## Shell

Persistent left navigation, global search, the operator's identity and
permissions. Every destructive or state-changing action routes through one
`InterventionDialog` that requires a non-empty reason and shows exactly what
will change. That component is the single choke point, so "every intervention
is audited" is structural rather than a habit.

## Sections

**Dashboard** — live orders, deliveries in flight, drivers online, stuck
deliveries, failed dispatches, offer acceptance rate.

**Restaurants and branches** — list, detail, menu review, approve / suspend /
close with a reason, documented administrative menu corrections (each one
writes an audit row naming the operator and the before/after values).

**Owners and administrators** — accounts, role assignment, explicit permission
grants, suspension.

**Drivers and KYC** — roster with online state; profile with vehicles and
documents; approve, reject or suspend with a reason. Documents are visible
only to roles holding `drivers.kyc.review`, and each view is itself audited,
since §12 restricts sensitive personal data to operational necessity.

**Deliveries and dispatch** — every delivery with full stage history; current
assignment; location freshness and operational H3 cell; offer history with
expiry, decline and acceptance; failed and stuck deliveries; cancel and
reassign, reason mandatory, audited.

**Promotions** — see [below](#manual-explore-promotions).

**Reporting** — operational and financial summaries, the earnings ledger,
search, filter, sort, paginate and CSV export of the permitted fields only.

**Audit and security** — the audit log and administrative activity, filterable
by actor, action, subject and date.

## Manual Explore promotions

Create against a restaurant or a branch; choose a placement; set priority and
a start and end date; activate, pause or stop. The list separates scheduled,
active, paused and expired, and each row names who created and last modified
it.

**Preview** calls `/admin/promotions/preview` and renders the ordering the
Customer Explore API would actually return — the same service the Customer API
uses, so the preview cannot disagree with reality.

The rules live in the backend: active and eligible first, higher priority
first, deterministic ties, automatic start and expiry, suspended restaurants
rejected, closed branches never shown as orderable, delivery-zone eligibility
still applied, and no promotion able to override availability or safety.

`promotions.type` is present and always `manual`. Billing, ad payments,
bidding, paid ranking and merchant self-service are explicitly not built and
have no columns.

## Tests

Supported-width message below 900 px and absent at 900 px · layouts at 900,
1024 and 1280 px · role-based navigation and permission-gated sections · KYC
approve/reject/suspend including the mandatory reason · dispatch monitoring
lists · cancel and reassign rejecting an empty reason and writing an audit row
· promotion create, schedule, priority, pause, expire, and the suspended-
restaurant rejection · preview ordering matching the backend · audit log
filtering · table loading, empty, error and offline states · keyboard-only
traversal of tables, filters, dialogs and export.
