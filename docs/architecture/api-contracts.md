# `/api/v1` contracts

The single contract between the backend and all three frontends. The Customer
app is frozen and binds to none of this; its integration is a later, separate
decision.

## Envelope

Success:

```json
{ "data": { }, "meta": { "request_id": "..." } }
```

Collections add pagination to `meta`:

```json
{ "data": [], "meta": { "page": 1, "per_page": 25, "total": 134, "request_id": "..." } }
```

Failure — one shape, always:

```json
{ "error": { "code": "OFFER_EXPIRED",
             "message": "This offer is no longer available.",
             "details": { },
             "request_id": "..." } }
```

`message` is end-user safe and localisable. Internal exception text, stack
frames, SQL and provider payloads never reach it — §10 forbids showing drivers
internal technical errors, and the same rule applies to both portals.

## Error codes

Stable strings, never renumbered. Frontends branch on `code`, never on
`message`.

| Code | HTTP | Meaning |
|---|---|---|
| `UNAUTHENTICATED` | 401 | no or invalid credentials |
| `SESSION_EXPIRED` | 401 | token or session no longer valid |
| `ACCOUNT_SUSPENDED` | 401 | suspended; tokens revoked |
| `FORBIDDEN` | 403 | authenticated but not permitted |
| `KYC_NOT_APPROVED` | 403 | driver action blocked by KYC state |
| `NOT_FOUND` | 404 | absent, or not visible to this actor |
| `VALIDATION_FAILED` | 422 | `details` maps field → messages |
| `IDEMPOTENCY_KEY_REUSED` | 409 | same key, different request body |
| `OFFER_EXPIRED` | 409 | deadline passed |
| `OFFER_TAKEN_BY_ANOTHER_DRIVER` | 409 | lost the race |
| `OFFER_NO_LONGER_ELIGIBLE` | 409 | eligibility lapsed |
| `INVALID_STAGE_TRANSITION` | 409 | `details` carries `from`, `to`, `allowed[]` |
| `DRIVER_HAS_ACTIVE_DELIVERY` | 409 | one active delivery per driver |
| `LOCATION_STALE` | 409 | last fix older than the TTL |
| `HANDOVER_CODE_INVALID` | 422 | wrong code; `details.attempts_remaining` |
| `HANDOVER_LOCKED` | 423 | attempt limit reached |
| `BRANCH_NOT_ACCESSIBLE` | 403 | branch outside the user's scope |
| `RESTAURANT_SUSPENDED` | 409 | e.g. promoting a suspended restaurant |
| `DISPATCH_H3_UNAVAILABLE` | 503 | H3 provider not configured |
| `PROVIDER_NOT_CONFIGURED` | 503 | a required external provider is absent |
| `RATE_LIMITED` | 429 | `details.retry_after_seconds` |

## Conventions

- **Auth.** Portals use Sanctum cookie sessions (`SameSite=Lax`, `Secure`,
  `HttpOnly`, CSRF). The Driver app uses a Sanctum bearer token kept in
  `flutter_secure_storage` — never `SharedPreferences`.
- **Idempotency.** `Idempotency-Key` header, required on accept, decline,
  stage advance, handover verify, order stage change and promotion mutation.
  Replay with the same key and same body returns the original response;
  same key with a different body is `IDEMPOTENCY_KEY_REUSED`.
- **Pagination.** `?page=&per_page=` (max 100). **Filtering** `?filter[x]=`.
  **Sorting** `?sort=-created_at`.
- **Rate limits.** Login 5/min/IP, OTP request 3/min/phone, handover verify
  5/delivery, location update 60/min/driver.
- **Timestamps.** ISO-8601 UTC with `Z`. Countdowns are always sent as an
  absolute `expires_at`, never as a remaining-seconds integer — a duration
  would let clock skew or a paused app extend the offer.
- **OpenAPI** at `/api/v1/openapi.json`, Scalar UI at `/api/v1/docs`.
  `packages/types` is generated from it, so the portals cannot drift.

## Auth

| Method | Path | Notes |
|---|---|---|
| `POST` | `/auth/login` | email/phone + password + device_name → bearer token (or a two-factor challenge) |
| `POST` | `/auth/logout` | revokes token / destroys session |
| `GET` | `/auth/me` | profile, roles, permissions, scopes |
| `POST` | `/auth/otp/request` | rate-limited; demo provider records only |
| `POST` | `/auth/otp/verify` | attempt-limited |

The demo OTP is **never** returned by these endpoints. An admin-authenticated
`GET /admin/demo/otp/{phone}` reveals it for testing — the same pattern used
for the handover code.

## Driver

| Method | Path | Notes |
|---|---|---|
| `GET` | `/driver/profile` | identity, vehicle, KYC state and reason |
| `POST` | `/driver/availability` | `{online: bool}`; rejects if KYC not approved |
| `POST` | `/driver/location` | `{lat,lng,accuracy_m,recorded_at}` → server derives `h3_cell` |
| `GET` | `/driver/offers` | pending offers, each with absolute `expires_at` |
| `POST` | `/driver/offers/{id}/accept` | idempotent; atomic; → delivery or a loss code |
| `POST` | `/driver/offers/{id}/decline` | records the decline, re-dispatches |
| `GET` | `/driver/delivery/current` | authoritative stage, never a local guess |
| `POST` | `/driver/delivery/{id}/advance` | `{to_stage}`; validated server-side |
| `POST` | `/driver/delivery/{id}/handover` | `{code}`; verify, complete, pay once |
| `GET` | `/driver/earnings` | `?period=today\|week`; ledger-backed |
| `GET` | `/driver/deliveries` | paginated history |

There is no driver endpoint that creates an offer, chooses a driver, or reads
a handover code. That absence is the design.

## Restaurant Owner

| Method | Path | Notes |
|---|---|---|
| `GET` | `/owner/restaurants` | with branches, open state, live order count |
| `GET` | `/owner/branches/{id}/dashboard` | orders, revenue, alerts |
| `GET` | `/owner/branches/{id}/orders` | `?filter[status]=` |
| `GET` | `/owner/orders/{id}` | detail incl. assigned-driver summary |
| `POST` | `/owner/orders/{id}/stage` | kitchen stages only |
| `GET/POST/PATCH` | `/owner/menu/categories[/{id}]` | |
| `GET/POST/PATCH` | `/owner/menu/items[/{id}]` | staged edits; one save |
| `POST` | `/owner/menu/items/{id}/image` | multipart |
| `PATCH` | `/owner/branches/{b}/items/{i}/availability` | immediate-save path |
| `PATCH` | `/owner/branches/{b}/items/{i}/inventory` | stock and threshold |
| `GET/PUT` | `/owner/branches/{id}/hours` | |
| `POST` | `/owner/branches/{id}/closure` | temporary closure |
| `GET/POST/PATCH/DELETE` | `/owner/staff[/{id}]` | within the owner's scope |
| `GET` | `/owner/reports` | single branch, or read-only aggregate |

`/owner/orders/{id}` returns the driver **only once assigned**, and only:

```json
"driver": { "display_name": "Patrick M.", "vehicle_type": "moto",
            "vehicle_plate": "KN 4821", "pickup_eta_at": "...",
            "stage": "toRestaurant",
            "contact": { "available": false, "reason": "masking_not_configured" } }
```

No phone number, no documents, no location history, no driver id that could be
used to look one up. There is no owner endpoint that lists drivers.

## Admin

| Method | Path |
|---|---|
| `GET` | `/admin/dashboard` |
| `GET/POST/PATCH` | `/admin/restaurants[/{id}]`, `/admin/branches[/{id}]` |
| `POST` | `/admin/restaurants/{id}/status` — reason required |
| `GET/POST` | `/admin/owners` |
| `GET` | `/admin/drivers`, `/admin/drivers/{id}` |
| `POST` | `/admin/drivers/{id}/kyc` — `{decision, reason}`, audited |
| `GET` | `/admin/orders`, `/admin/deliveries`, `/admin/deliveries/{id}` |
| `GET` | `/admin/dispatch/offers`, `/admin/dispatch/attempts` |
| `POST` | `/admin/deliveries/{id}/cancel` — **reason mandatory**, audited |
| `POST` | `/admin/deliveries/{id}/reassign` — **reason mandatory**, audited |
| `GET/POST/PATCH` | `/admin/promotions[/{id}]` |
| `POST` | `/admin/promotions/{id}/state` — activate/pause/stop |
| `GET` | `/admin/promotions/preview` — the ordering Explore would return |
| `GET` | `/admin/audit-logs`, `/admin/earnings`, `/admin/reports` |
| `GET` | `/admin/demo/handover-code/{delivery}` — demo only, audited |

`cancel` and `reassign` reject an empty or whitespace-only reason with
`VALIDATION_FAILED`. The audit row is written in the same transaction as the
intervention, so an un-audited intervention is not representable.

## Realtime

Redis pub/sub, with an HTTP fallback the demo relies on:
`GET /api/v1/events?since={cursor}` returns events after the cursor and a new
cursor. Clients poll it at 3 s when the socket is down.

Events: `offer.created`, `offer.expired`, `offer.taken`, `delivery.assigned`,
`delivery.stage_changed`, `order.changed`,
`promotion.state_changed`, `restaurant.availability_changed`.

**Events are notifications, not state.** On reconnect every client refetches
the authoritative resource rather than replaying missed events, so no surface
can sit on stale local state after a disconnection.
