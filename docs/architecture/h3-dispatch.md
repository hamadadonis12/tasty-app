# H3 dispatch

Driver assignment is decided by the backend alone. The Driver app has no
function that creates, selects or assigns an offer — the current
`_triggerSimulatedOffer` in `apps/driver/lib/main.dart:78` is deleted, not
ported.

## Resolution: H3 res 8, configurable

`config/dispatch.php` → `h3.resolution`, default `8`.

| Res | Avg cell area | Avg edge | Ring 1 span | Ring 2 span |
|---|---|---|---|---|
| 7 | 5.16 km² | 1.22 km | ~3.7 km | ~6.1 km |
| **8** | **0.74 km²** | **0.46 km** | **~1.4 km** | **~2.3 km** |
| 9 | 0.11 km² | 0.17 km | ~0.5 km | ~0.9 km |

**Why 8 for Kinshasa.** The city is ~2,000 km² of built-up area with heavy,
unpredictable congestion on a sparse arterial network — Boulevard du 30 Juin,
Avenue Kasa-Vubu, Lumumba. A realistic first-choice pickup radius is roughly
1–2 km, because anything further is 20+ minutes in traffic regardless of
straight-line distance.

- At res 8, ring 1 is ~1.4 km across and ring 2 ~2.3 km, so the first two ring
  expansions map almost exactly onto the useful pickup radius. Ranking gets
  meaningful separation from the first expansion.
- Res 7 cells are 5 km² — most of Gombe in one cell, so every candidate ties at
  grid distance 0 and ranking collapses to the tie-breakers.
- Res 9 cells are 170 m across, so a normal pickup radius needs ring 6–12.
  That is 127–547 cells per query for no extra ranking fidelity, and drivers
  flicker between cells on GPS jitter alone.
- Indexing the whole built-up area at res 8 is ~2,700 cells — small enough to
  hold zone membership as a plain table.

Resolution is configuration, not a constant. Denser zones can move to 9 later
by changing config and re-indexing; nothing in the code assumes 8.

## Storage

H3 cells are stored as **15-character lowercase hex strings**, never as
integers — PHP integers are signed 64-bit and H3 indexes use the full range, so
integer storage risks sign corruption. Column type `char(15)`, indexed.

Indexed cells: `driver_locations.h3_cell`, `branches.h3_cell`,
`customer_addresses.h3_cell`, `delivery_zones.h3_cell`.

## The `H3Index` port

```php
interface H3Index {
    public function latLngToCell(float $lat, float $lng, int $res): string;
    public function cellToLatLng(string $cell): array;   // [lat, lng]
    public function gridDisk(string $cell, int $k): array;    // cells within k
    public function gridRing(string $cell, int $k): array;    // cells at exactly k
    public function gridDistance(string $from, string $to): int;
    public function isConfigured(): bool;
}
```

`FfiH3Index` binds `foysal50x/h3-php` (FFI over Uber's libh3, `brew install
h3`). FFI is the only route to real H3 from PHP — there is no pure-PHP port
worth trusting for geometry.

If FFI or libh3 is unavailable the container binds `UnavailableH3Index`, whose
every method throws `H3NotConfiguredException`. It does **not** silently fall
back to radius matching: §7 requires hexagonal cells, and a circular fallback
pretending to be H3 would be exactly the kind of quiet lie the brief forbids.
Dispatch fails loudly with `DISPATCH_H3_UNAVAILABLE` instead.

Distance for ETA comes from `RouteEstimator`. The demo adapter is
`H3GridRouteEstimator`: `gridDistance × avg_edge_km(res) × detour_factor ÷
speed_kmh`, with `detour_factor` 1.4 and `speed_kmh` 18 for Kinshasa moto
traffic, both configurable. Its results are flagged `estimator: "h3-grid"` so
no surface presents them as road routing.

## Eligibility

Evaluated in SQL where possible, in one query per ring expansion. A driver is
a candidate only when **all** hold:

| Condition | Source |
|---|---|
| Managed by TastyLife | `drivers.managed_by = 'tastylife'` |
| Authenticated, session live | active token, `users.suspended_at is null` |
| KYC approved | `drivers.kyc_status = 'approved'` |
| Online | `drivers.availability = 'online'` |
| Location fresh | `driver_locations.recorded_at > now() - dispatch.location_ttl` (default 90 s) |
| No active delivery | no `deliveries` row for the driver in a non-terminal stage (grouped offers: see below) |
| Allowed in the zone | branch's zone ∈ driver's permitted zones |
| Vehicle eligible | `driver_vehicles.type` ∈ the order's `allowed_vehicle_types` |
| Order ready | order is `ready` (dispatch starts when the kitchen marks it ready; there is no early-start window) |

Every rejection is recorded on the `dispatch_attempts` row with its reason, so
Admin can answer "why did nobody get this order".

## Ring expansion

From the **branch** cell — pickup drives the search, not the customer.

```
k = 0
while k <= dispatch.max_ring (default 4):
    candidates += eligible drivers in gridDisk(branchCell, k)
    if count(candidates) >= dispatch.min_candidates (default 3): break
    k += 1
```

Exhausting `max_ring` with no candidate marks the dispatch attempt
`no_drivers_available` and schedules a retry; it never widens to the whole
city.

## Ranking

Score ascending, lowest wins:

```
score = w_pickup  * gridDistance(driverCell, branchCell)
      + w_eta     * max(0, pickupEtaMinutes - prepRemainingMinutes)
      + w_fair    * (-idleMinutes)
```

Default weights `w_pickup 1.0`, `w_eta 0.5`, `w_fair 0.25`, all configurable.
The ETA term rewards arriving *as the food is ready* rather than earliest: a
driver who beats the kitchen by ten minutes is not better than one who arrives
on time. The fairness term lifts long-idle drivers.

**Deterministic tie-breaking**, in order: lower grid distance → longer idle
time → lower `drivers.id`. No randomness anywhere, so tests assert an exact
ordering and two runs on the same data always produce the same offer sequence.

Restaurant-to-customer distance does **not** enter pickup ranking. It is used
for delivery-zone validation, payout and delivery-effort estimation. The total
route (driver→branch→customer) is stored on the delivery for ETA and
reporting.

## Offers and atomic acceptance

`dispatch_offers`: `delivery_id`, `driver_id`, `status`, `expires_at`,
`rank`, `offered_at`, `responded_at`.

- **The backend sets `expires_at`.** The app renders a countdown from it and
  can do nothing else — it cannot extend, refresh or reinterpret the deadline.
- Partial unique index: at most one `accepted` offer per delivery.
  `create unique index one_accepted_offer_per_delivery on dispatch_offers
  (delivery_id) where status = 'accepted'`.
- Acceptance runs in a transaction with `select ... for update` on the
  delivery row, then a conditional update:
  `update dispatch_offers set status='accepted' where id=? and status='offered'
   and expires_at > now()`.
  Zero rows affected means the caller lost, and the reason is derived from the
  current state.

Outcomes returned to the loser or the late caller:

| Situation | Code |
|---|---|
| Another driver won | `OFFER_TAKEN_BY_ANOTHER_DRIVER` |
| Deadline passed | `OFFER_EXPIRED` |
| Driver no longer eligible | `OFFER_NO_LONGER_ELIGIBLE` |
| Same driver accepting twice | **200 with the same delivery** — idempotent |

Idempotency is by `(offer_id, driver_id)`, not by request body: a retried
accept from the winner returns the identical delivery payload and creates no
second delivery, no second event and no second earnings row.

## Grouped deliveries (tracker G-124)

Off unless the `grouped-deliveries` feature is switched on for the branch's
city (admin console, Features, per city). When a delivery is dispatched, or
re-dispatched, `DeliveryGrouping` also looks for a driver who:

- holds exactly one live delivery, not yet collected (`assigned`,
  `toRestaurant`, `atRestaurant`) and not grouped already;
- collects it from the same branch, or one at most
  `dispatch.grouping.max_branch_rings` (default 1) away;
- would take the second customer the same way: the two drop-offs, seen from
  the second branch, at most `max_bearing_degrees` (default 45) apart;
- would make the first customer wait at most `max_extra_minutes` (default 8)
  longer: the detour driver -> first branch -> second branch -> first
  customer against the direct leg, plus `handling_minutes` (default 2).

That driver gets an offer naming the delivery it joins
(`dispatch_offers.grouped_with_delivery_id`, `group_extra_minutes`), alongside
the usual offers to free drivers; the first to accept wins. Acceptance locks
the first delivery and checks again that it is still the driver's only one
and not collected, or answers `OFFER_NO_LONGER_ELIGIBLE` (`group_not_possible`).

Each order keeps its own delivery, hand-over code and tracking; the two share
a `group_id`. The index that held one live delivery per driver is now
`one_active_delivery_per_driver_slot` on `(driver_id, driver_slot)` with
`driver_slot` 1 or 2: an ordinary assignment takes slot 1, a grouped one the
free slot, so the database still refuses a double assignment and a third
order. The driver app shows the delivery to act on now - anything still to
collect first, then in the order taken - and lists the other.

## Tests this design owes

Concurrency is the one that actually matters: two real connections issuing
`accept` on the same offer inside overlapping transactions, asserting exactly
one 200 and one `OFFER_TAKEN_BY_ANOTHER_DRIVER`, and exactly one delivery row.
A mocked or sequential test does not prove this and will not be accepted as
proof.
