# Data model

PostgreSQL 17. Every table has `id bigserial`, `created_at`, `updated_at`.
Rows the API exposes also carry a `public_id uuid` — external identifiers are
never sequential integers, so an order or delivery id cannot be enumerated.

Money is `integer` in **centimes CDF**. No floats, anywhere.
Coordinates are `numeric(9,6)`. H3 cells are `char(15)`.
All timestamps are `timestamptz` and stored in UTC.

## Accounts

| Table | Notes |
|---|---|
| `users` | `email` unique, `phone` unique, `password`, `suspended_at`, `suspended_reason` |
| `roles` | `tastylife_admin`, `restaurant_owner`, `restaurant_staff`, `driver` |
| `permissions` | fine-grained, e.g. `drivers.kyc.approve`, `deliveries.reassign` |
| `role_permission`, `role_user` | joins |
| `personal_access_tokens` | Sanctum, for the Driver app |
| `sessions` | Sanctum SPA cookie sessions for both portals |

Suspension is enforced in middleware on every authenticated request, not only
at login: `suspended_at is not null` → `401 ACCOUNT_SUSPENDED` and all the
user's tokens are deleted.

## Restaurants and branches

| Table | Notes |
|---|---|
| `restaurants` | `name`, `slug`, `status` (`pending`/`active`/`suspended`/`closed`) |
| `restaurant_users` | user ↔ restaurant, with `role` and `branch_scope` |
| `branches` | `restaurant_id`, `name`, `lat`, `lng`, `h3_cell`, `status`, `delivery_zone_id` |
| `branch_hours` | `branch_id`, `weekday` 0–6, `opens_at`, `closes_at` (time), supports split shifts |
| `branch_closures` | `branch_id`, `starts_at`, `ends_at`, `reason` — temporary closure |
| `delivery_zones` | named operational zones |
| `delivery_zone_cells` | `zone_id`, `h3_cell` — zone membership as cells, unique together |

**Next opening** is computed from `branch_hours` minus any covering
`branch_closures`, in the branch's timezone (`Africa/Kinshasa`), looking
forward up to 14 days. This is what "out of stock until next opening"
resolves against, so it gets its own unit tests including the
closed-all-week and closure-spanning-the-next-open-slot cases.

## Menus and inventory

| Table | Notes |
|---|---|
| `menu_categories` | `restaurant_id`, `name`, `position` |
| `menu_items` | `category_id`, `name`, `description`, `price_centimes`, `image_path` |
| `menu_item_modifier_groups` | `min_select`, `max_select`, `required` |
| `menu_item_modifiers` | `price_delta_centimes` |
| `branch_menu_items` | **per-branch** availability — `availability` (`available`/`out_of_stock_until_open`/`hidden`), `out_of_stock_until`, `stock_count`, `low_stock_threshold` |

Availability is per branch, not per item: the same burger can be out of stock
in Gombe and available in Limete. Item text and price live on `menu_items`
(restaurant-wide); availability and stock live on `branch_menu_items`.

## Customers and orders

| Table | Notes |
|---|---|
| `customers`, `customer_addresses` | address carries `lat`, `lng`, `h3_cell` |
| `orders` | `public_id`, `branch_id`, `customer_id`, `status`, `placed_at`, `ready_at`, `total_centimes`, `allowed_vehicle_types` |
| `order_items`, `order_item_modifiers` | priced at capture time, never re-read from the menu |
| `order_events` | append-only status history |

Order status: `placed → accepted → preparing → ready → dispatched →
picked_up → delivered`, plus `cancelled`. Kitchen owns `accepted`,
`preparing`, `ready`. Dispatch and the driver own the rest — an owner cannot
set `picked_up` or `delivered`.

## Drivers

| Table | Notes |
|---|---|
| `drivers` | `user_id`, `managed_by` (`tastylife`), `kyc_status`, `availability`, `last_online_at` |
| `driver_vehicles` | `type` (`moto`/`bicycle`/`car`), `plate`, `active` |
| `driver_documents` | `type`, `file_path`, `status`, `reviewed_by`, `reviewed_at` |
| `driver_kyc_events` | append-only KYC transitions with actor and reason |
| `driver_devices` | push token, platform, `last_seen_at` |
| `driver_locations` | `driver_id`, `lat`, `lng`, `h3_cell`, `accuracy_m`, `recorded_at` |

`driver_locations` is append-only and carries a covering index on
`(driver_id, recorded_at desc)`. `drivers.current_location_id` points at the
latest row so eligibility is one join, not a lateral over history.

Driver documents are **never** exposed to restaurant users. The owner-facing
driver resource has exactly five fields: display name, vehicle type, vehicle
plate, pickup ETA, delivery stage.

## Dispatch and delivery

| Table | Notes |
|---|---|
| `dispatch_attempts` | one per dispatch run: `delivery_id`, `ring_reached`, `candidates_found`, `outcome` |
| `dispatch_attempt_rejections` | per-driver rejection reason, so "why no driver" is answerable |
| `dispatch_offers` | `delivery_id`, `driver_id`, `status`, `rank`, `expires_at`, `responded_at` |
| `deliveries` | `public_id`, `order_id`, `driver_id`, `stage`, `branch_h3`, `customer_h3`, `pickup_eta_at`, `dropoff_eta_at`, `payout_centimes` |
| `delivery_events` | append-only: `from_stage`, `to_stage`, `actor_type`, `actor_id`, `reason`, `occurred_at` |

Constraints that carry real weight:

- `create unique index one_accepted_offer_per_delivery on dispatch_offers (delivery_id) where status = 'accepted';`
- `create unique index one_active_delivery_per_driver on deliveries (driver_id) where stage not in ('delivered','cancelled','reassigned');`
- `deliveries.stage` is a check-constrained enum; transitions are validated in
  the service **and** every accepted transition writes a `delivery_events` row
  in the same transaction. A stage is never overwritten without an event.

## Handover

| Table | Notes |
|---|---|
| `handover_codes` | `delivery_id`, `code_hash`, `algo`, `expires_at`, `verified_at` |
| `handover_attempts` | `delivery_id`, `driver_id`, `result`, `ip`, `attempted_at` — **never the submitted value** |

The plaintext code exists once, in the response to the *customer-side* issue
call, and is then unrecoverable. `code_hash` is Argon2id. No API reachable by
a driver token returns or compares the plaintext. `handover_attempts` records
`result` only — recording the submitted digits would recreate the leak the
hashing removes.

Attempt limit: 5 per delivery, then `HANDOVER_LOCKED` and an audit entry;
unlocking is an admin action with a reason.

## Earnings

| Table | Notes |
|---|---|
| `driver_earnings` | `driver_id`, `delivery_id` **unique**, `amount_centimes`, `breakdown` jsonb, `earned_at` |

The unique index on `delivery_id` is what makes "earnings created exactly
once" true even under a retried completion — not application logic alone.

## Promotions

| Table | Notes |
|---|---|
| `promotions` | `restaurant_id`, `branch_id` nullable, `placement`, `priority`, `starts_at`, `ends_at`, `state`, `type` (`manual`), `created_by`, `updated_by` |
| `promotion_events` | append-only state history with actor |

`type` exists now and is always `manual`, so paid placements can be added
later without a migration on live rows. Billing, bidding and self-service are
explicitly out of scope and no columns for them are created.

## Cross-cutting

| Table | Notes |
|---|---|
| `notifications` | `user_id`, `type`, `payload` jsonb, `read_at`, `provider`, `simulated` bool |
| `idempotency_keys` | `key`, `user_id`, `endpoint`, `request_hash`, `response_body`, `status`, unique on `(key, user_id)` |
| `audit_logs` | `actor_id`, `actor_role`, `action`, `subject_type`, `subject_id`, `reason`, `before` jsonb, `after` jsonb, `ip`, `created_at` |

`notifications.simulated` is set from the provider port, so an admin reading
the log can tell a real push from a recorded one. Nothing in the system claims
a message was sent when the provider was not configured.

Audit entries are mandatory for: KYC decisions, restaurant/branch status
changes, delivery cancellation and reassignment, promotion changes, staff
permission changes, suspensions, and handover unlocks. Each carries the
operator's reason where the brief requires one.
