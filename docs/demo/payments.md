# Payments

Customers can pay for an order by mobile money (M-Pesa, Orange Money, Airtel
Money). Cash to the driver remains the default and needs nothing from this
module.

## Current status

**No real gateway is connected and no money has ever moved through this
system.** What exists is the part that does not depend on a merchant
contract:

- `payments` and an append-only `payment_events` history, with database
  checks on status, method and amount, and a partial unique index allowing one
  live payment per order.
- A state machine (`App\Domain\Payments\PaymentStatus`):
  pending → processing → succeeded → refunded, with failed and cancelled as
  endings. Only `PaymentService` writes the status.
- Signed provider callbacks at `POST /api/v1/payments/webhooks/{provider}`.
  A callback that is unsigned, mis-signed or older than five minutes is
  refused with 401. The same callback delivered twice is applied once. A
  success reported for a payment that already ended is not applied; it is
  recorded and logged at `critical` for someone to reconcile.
- `App\Domain\Payments\PaymentGateway`, the seam a real provider plugs into.

| Environment | Gateway | Behaviour |
|---|---|---|
| `local`, `testing` | `SimulatedPaymentGateway` | Accepts at once. The outcome is sent by `php artisan payments:simulate {payment} [succeeded\|failed]` as a signed callback through the real webhook endpoint. Responses say `simulated: true`. |
| Anything else | `UnconfiguredPaymentGateway` | Refuses to start a payment (`PROVIDER_NOT_CONFIGURED`) and accepts no callback. |

## The API

```
POST /api/v1/customer/orders/{order}/payments   Idempotency-Key required
     { "method": "orange_money", "phone": "0890001234" }
GET  /api/v1/customer/payments/{payment}
```

The customer's number is passed to the provider and only its last four digits
are kept. The app learns the outcome from the payment endpoint or from a
`payment.changed` realtime event.

## Adding a real gateway

1. Implement `PaymentGateway`. `parseCallback` must authenticate the callback
   with whatever the provider uses (signature, mutual TLS, IP allow-list plus
   a status query) and return `null` for anything it cannot authenticate.
   It must also return the amount and currency the provider says were paid,
   as the provider reports them. `PaymentService` never marks a payment paid
   when either is missing or differs from the payment: the payment fails, the
   money that moved is flagged for refund, and an alert is logged (audit
   NF-024).
2. Add it as a value of `PAYMENT_GATEWAY` in `AppServiceProvider`, keeping the
   simulated gateway unreachable outside local and testing.
3. Test it against the provider's sandbox before any customer sees it.

Refunds are part of the state machine but no code issues one yet: a refund is
a provider call that needs a real gateway to mean anything.

The customer and admin apps do not offer mobile-money payment yet; that UI
belongs with the first real gateway.
