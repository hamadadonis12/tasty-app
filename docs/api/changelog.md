# API changelog

Newest first. See [versioning.md](versioning.md) for what needs notice.

## 2026-12-12

Added (older apps keep working):

- Photos on a problem report (HungerStation plan S2):
  `POST /customer/disputes/{dispute}/photos` (multipart, one `photo`: JPEG,
  PNG or WebP, up to `SUPPORT_DISPUTE_PHOTO_MAX_KB`, at most
  `SUPPORT_DISPUTE_PHOTOS_MAX` (3) on a report, only on the customer's own
  open report). Stored re-encoded without metadata and encrypted; each photo
  is shown through `GET /files/dispute-photos/{photo}`, a signed link that
  works for `SUPPORT_DISPUTE_PHOTO_LINK_MINUTES` (5). Console:
  `GET /admin/disputes/{dispute}/photos/{photo}` (audited).
- A customer's dispute (`POST /customer/orders/{order}/disputes`,
  `GET /customer/disputes`) now carries `case_reference` (the support case's,
  e.g. `SC-7Q2M4KX1`), `reply_by` (the case's response target, until support
  first answers) and `photos[]` (`id`, `url`, `expires_at`, `removed`). The
  console's `GET /admin/disputes/{dispute}` adds `case` and `photos[]`.
- A push and inbox entry of type `support.case_changed` (`case_id`,
  `case_kind`: `dispute` or `request`, `status`, `reference`) when staff move
  a customer's problem report on, or acknowledge, answer or close a message
  they sent. It replaces `support.replied` and, like order pushes, is not
  pushed to a customer who turned order updates off.
- A very late order (plan S4): orders carry `late_cancel` (`promised_by`,
  `opens_at`, `available`, `support_instead`, `refund_centimes`), null where
  it does not apply. While `available`, `POST /customer/orders/{order}/cancel`
  also cancels an accepted order, for a full refund; it is refused with
  `INVALID_STAGE_TRANSITION` and `details.hint` `picked_up`
  (`details.support_instead: true`) or `not_late_enough`. Such an order's
  `cancellation_code` is the new `late_order` (also in the
  `order.status_changed` event schemas).
Added (new endpoints; nothing existing changes):

- POS integration API v1 ([pos-api.md](../integrations/pos-api.md)): for a
  restaurant's till, under `/pos/locations/{location}` with a partner key of
  an app with the new scope `pos:integrate`: `GET` and `PATCH` the location,
  `GET /orders`, `GET /orders/{order}`, `POST .../accept`, `.../reject`,
  `.../status`, `GET /store`, `PUT /store/status`, `PUT` and `DELETE
  /store/busy`, `POST /items/snooze`, `/items/unsnooze`, `POST /menu`, `GET
  /menu/imports/{import}`. Events to the till's address: `order.created`,
  `order.updated`, `order.cancelled`, `courier.assigned`, `courier.arrived`,
  `courier.picked_up`, `store.status_changed`. Restaurant portal:
  `/owner/branches/{branch}/integration...` (owners and managers; the
  `attention` read for anyone who sees orders). Console:
  `/admin/integrations...`.
- Partner API: a key made for one POS location answers `403` on
  `/partner/*`. Partner apps may now hold `pos:integrate`.
Added (restaurant operations, [restaurant-ops-research.md](../product/restaurant-ops-research.md);
older apps keep working):

- Opening hours per channel: `PUT /owner/branches/{branch}/hours` takes an
  optional `channel` (`all`, `delivery`, `pickup`) and replaces only that
  channel's week; `GET .../hours` adds `delivery_hours`, `pickup_hours`,
  `special_days`, `open_for`, `pause`, `busy_choices`, `pause_choices` and
  `auto_accept`. Special days: `POST /owner/branches/{branch}/special-days`,
  `DELETE /owner/branches/{branch}/special-days/{date}`.
- Busy and pause: `PUT .../busy` no longer needs `for_minutes` (left out: until
  the end of today's service); `POST /owner/branches/{branch}/pause`
  (`minutes` 15/30/60 or `until: end_of_day`), `DELETE .../pause`,
  `GET /owner/branches/{branch}/operations` (with `seconds_left` for a
  countdown). Closures carry `kind` (`closure` or `pause`).
- Automatic acceptance: `PUT /owner/branches/{branch}/auto-accept`;
  `PUT /admin/branches/{branch}/auto-accept` (`override`: `on`, `off` or null).
  Owner orders carry `auto_accepted_at` and `preparation_minutes`; the list
  takes `auto_accepted=1`.
- Menus per branch: `GET|POST /owner/branches/{branch}/menus`,
  `PATCH|DELETE .../menus/{menu}`, `POST .../menus/{menu}/copy`,
  `PUT .../menus/{menu}/branches`, `PUT .../menus/{menu}/serving-times`,
  `PATCH /owner/branches/{branch}/menu/items/{item}/branch-price`.
  `GET .../menu` takes `?menu=` and adds `menu`, `branch_price_centimes` and
  `effective_price_centimes`; `POST .../menu/categories` takes `menu_id`.
- Customer: the menu's `branch` adds `pickup_state`, `delivery_hours`,
  `pickup_hours` and `special_days`; each category adds `menu_id`. Prices on
  the menu, in search, in the basket and on orders are the branch's own when
  it has one. `state` follows the delivery hours. Partner menu adds
  `branch_prices`.

## 2026-12-11

Added (new endpoints; older apps keep working):

- In-app calls between an order's customer and its driver, over the internet
  ([in-app-calls.md](../ops/in-app-calls.md)): `POST /customer/orders/{order}/calls`
  and `POST /driver/delivery/{delivery}/calls` start one; `GET /calls/current`,
  `GET /calls/{call}`, `POST /calls/{call}/accept`, `.../decline`, `.../end`,
  `GET` and `POST /calls/{call}/signals` (WebRTC offer, answer and candidates)
  answer only the call's two people. Answers carry the other person's first
  name and, while the call is live, `connection` (STUN/TURN servers with an
  expiring password). New error `CALL_NOT_ALLOWED` with `details.reason`. New
  feed events `call.ringing`, `call.accepted`, `call.ended` on the customer's
  and driver's channels (`call.signal` on the socket only). `POST /devices`
  takes an optional `voip_token` (an iPhone's PushKit token). Console:
  `GET /admin/orders/{order}/calls`.

## 2026-12-10

Added (admin console only; the apps and the restaurant portal are not affected):

- Network access to the admin console ([admin-vpn.md](../ops/admin-vpn.md)):
  every `/admin/*` endpoint now also answers `403 ADMIN_NETWORK_NOT_ALLOWED`
  when the caller's address is not one of the server's fixed addresses, the
  admin VPN, or an address added in the console. New endpoints, all needing
  the new permission `admin.network.manage`: `GET /admin/network`,
  `GET /admin/network/waiting`, `POST /admin/network/allowances`,
  `DELETE /admin/network/allowances/{allowance}`,
  `POST /admin/network/requests/{request}/approve` (`duration`: `24h`, `7d`
  or `permanent`) and `.../deny`. `/admin-gate/*` is asked by Caddy on the
  private network only (the address check and the "Request access" pages);
  it does not exist on the public address.

## 2026-12-08

Added (no client changes needed; older apps keep working):

- Orders for later (tracker G-124): `GET /customer/branches/{branch}/slots`
  lists the times a customer may choose. `POST /customer/cart/validate` and
  `POST /customer/orders` take an optional `scheduled_for`; such an order has
  the new status `scheduled` until it is released to the restaurant, then
  follows the usual flow. Order resources carry `scheduled_for`,
  `is_scheduled`, `can_cancel`; owner orders take `?scheduled=1` (and `?live=1`
  no longer includes them). New error `SLOT_UNAVAILABLE`, new cancellation
  code `schedule_missed`.
- Tips for drivers (tracker #54): optional `tip_centimes` on cart validation
  (added to `payable_total_centimes`, with the `tips` options) and on order
  placement; `POST /customer/orders/{order}/tip` pays one after delivery.
  Orders carry `tip_centimes`, `amount_due_centimes` and a `tip` block; driver
  earnings carry tips per delivery and `tips_centimes` per currency (included
  in `total_centimes`); payments carry `purpose`. New error `TIP_NOT_ALLOWED`.
- Proof of delivery (feature #41): `POST /driver/delivery/{delivery}/proof-photo`,
  `POST /driver/delivery/{delivery}/left-at-door`, `leave_at_door` on order
  placement, a `proof` block on the driver's and the admin's delivery, and
  `proof_of_delivery` on the customer's order left at the door. Photos are
  served only by signed links, `GET /files/delivery-proofs/{delivery}`. New
  error `PROOF_PHOTO_REQUIRED`; an altered or expired signed link answers
  `FORBIDDEN`.

Review fixes (same release): slots take at most `ORDER_SCHEDULING_MAX_PER_SLOT`
orders per branch (default 5; a full slot is not offered, and placing into it
is refused with `SLOT_UNAVAILABLE`, reason `full`). `GET /customer/orders/active`
adds `meta.also_active` (other orders on their way). Admin delivery and order
answers give the proof photo as `has_photo` with no link; the console opens
it through `GET /admin/deliveries/{delivery}/proof-photo`, audited per view.

Changed: none of the above changes an existing field's meaning, except that
the order statuses gain `scheduled`. A client that does not know it shows
the order as not yet started.

## 2026-12-05

Added (no client changes needed):

- `POST /customer/auth/refresh` — swaps the customer's token for a new one
  that lasts thirty days from now, returning `{token, expires_at}`. The old
  token keeps working for five minutes, so a reply lost on a bad connection
  does not sign anyone out. The customer app calls it every few days, so a
  customer who uses the app is no longer signed out thirty days after
  signing in.

Nothing changed or removed.

## 2026-11-10

Added (no client changes needed):

- `POST /driver/signup`, `POST /driver/signup/verify` — drivers can apply from the app.
- `GET|POST /driver/documents` — identity papers for review.
- `GET /admin/drivers/{driver}/documents/{document}` — a reviewer opens one.
- `POST /customer/orders/{order}/payments`, `GET /customer/payments/{payment}`,
  `POST /payments/webhooks/{provider}` — mobile-money payments.
- `DELETE /customer/account` — a customer deletes their account.
- `POST|DELETE /devices` — push notification registration.
- `POST /auth/login/two-factor`, `POST|DELETE /auth/two-factor`,
  `POST /auth/two-factor/confirm` — two-factor sign-in.
- `GET|PUT /admin/features` — feature flags.
- `GET /app/version` — whether an app version is still served.
- `GET /system/metrics` — Prometheus metrics, behind a token.
- `POST /auth/login` may now answer `{two_factor_required, challenge}`
  instead of a token, for accounts with two-factor on.
- `GET /auth/me` adds `two_factor_enabled` and `two_factor_required`.
- The driver delivery's `dropoff` adds `call`, and `dropoff.phone` is now a
  masked number or null — never the customer's own number.

Changed:

- Admin endpoints answer `403 TWO_FACTOR_REQUIRED` to an administrator
  without two-factor when `TWO_FACTOR_REQUIRED_FOR_ADMINS` is on (the default
  outside local and testing).

Nothing removed.
