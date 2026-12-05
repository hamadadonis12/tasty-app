# API changelog

Newest first. See [versioning.md](versioning.md) for what needs notice.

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
