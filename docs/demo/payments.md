# Payments

Customers choose how to pay at checkout: cash to the driver (the default) or
mobile money (M-Pesa, Orange Money, Airtel Money). All amounts are Congolese
francs (CDF); an order in any other currency is refused with
`CURRENCY_NOT_ACCEPTED` (tracker RM-22).

## Current status

**No real gateway is connected and no money has ever moved through this
system.** Everything that does not depend on a merchant contract is built and
tested against the `PaymentGateway` interface:

- `payments` and an append-only `payment_events` history, with database
  checks on status, method and amount, and a partial unique index allowing one
  live payment per order.
- A state machine (`App\Domain\Payments\PaymentStatus`):
  pending → processing → succeeded → refunded, with failed and cancelled as
  endings. Only `PaymentService` writes the status.
- Signed provider callbacks at `POST /api/v1/payments/webhooks/{provider}`.
  A callback that is unsigned, mis-signed or older than five minutes is
  refused with 401. The same callback delivered twice is applied once. A
  callback whose amount or currency differs from the payment is never applied:
  it is recorded, the payment fails, and an alert is logged at `critical`.
- The way to pay chosen at checkout is stored on the order
  (`orders.payment_method`), and the payment is started on that network.
- Holding prepaid orders, expiring unpaid ones and refunding cancelled paid
  ones (below).

| Environment | Gateway | Behaviour |
|---|---|---|
| `local`, `testing` | `SimulatedPaymentGateway` | Accepts at once. The outcome is sent by `php artisan payments:simulate {payment} [succeeded\|failed]` as a signed callback through the real webhook endpoint. Refunds succeed at once. The app shows "Demo payment — nothing is charged". |
| Anything else | `UnconfiguredPaymentGateway` | Mobile money is not offered at checkout, an order asking for it is refused with `PAYMENT_METHOD_UNAVAILABLE`, and no callback is accepted. Cash orders work as usual. |

## How an order is paid

1. The app asks `GET /api/v1/customer/payment-options` which ways to pay are
   offered. Mobile money is offered only when a gateway can take it and the
   `mobile-money-payments` flag is on. The answer also says whether payments
   are `simulated`; the app shows the demo notice only then.
2. `POST /api/v1/customer/cart/validate` prices the basket. With
   `discount_code` and `loyalty_points` it also says whether the code is
   accepted (and why not, in the request's language), the points balance,
   what the chosen points take off, and `payable_total_centimes`.
3. `POST /api/v1/customer/orders` with `payment_method` (`cash`, `mpesa`,
   `orange_money`, `airtel_money`) and `client_payable_centimes`. The server
   prices everything again; any other amount is refused with `PRICE_CHANGED`.
4. A mobile-money order with something to pay is **held**: the restaurant
   does not see it, cannot start it, and gets no realtime event for it. The
   customer has `PAYMENT_ORDER_TIMEOUT_MINUTES` (15) to pay with
   `POST /api/v1/customer/orders/{order}/payments` (Idempotency-Key required,
   `{ "phone": "0890001234" }`; `method` may be left out). One payment per
   order: a retry or double tap returns the same payment.
5. When the provider confirms, the order is released to the restaurant and
   the time it has to accept counts from that moment. A failed payment keeps
   the order held so the customer can try again.
6. `orders:expire-unpaid` (every minute) cancels an order still unpaid after
   the timeout and gives back its stock, points and discount code. A payment
   still being approved on the customer's phone is given until
   `PAYMENT_PROCESSING_TIMEOUT_MINUTES` first.
7. A paid order that is cancelled is refunded once through the gateway by the
   `RefundPayment` job (provider idempotency key `refund-{payment id}`,
   retried with the same key). A refund the provider finishes later is
   completed by its `refunded` callback. If no gateway can refund, the payment
   stays flagged (`refund_required_at`, `refund_failure_reason`) for
   operations.

Cash orders are not held and never expire.

## Settings

| Variable | Default | Meaning |
|---|---|---|
| `PAYMENT_GATEWAY` | `simulated` | Which adapter takes payments. `simulated` only works in local and testing. |
| `PAYMENT_ORDER_TIMEOUT_MINUTES` | 15 | How long a mobile-money order waits for its payment. |
| `PAYMENT_PROCESSING_TIMEOUT_MINUTES` | 15 | How long a payment the provider never answers for blocks a retry. |
| `PAYMENT_WEBHOOK_TOLERANCE_SECONDS` | 300 | Oldest signed callback accepted. |
| `PAYMENT_SIMULATED_WEBHOOK_SECRET` | from `APP_KEY` | Signing secret of the simulated gateway only. |
| `ORDER_ACCEPTED_CURRENCIES` | `CDF` | Currencies orders are taken in. |
| `FEATURE_MOBILE_MONEY_PERCENT` | 100 | Rollout of the `mobile-money-payments` flag. |

## The sandbox end-to-end (not run yet)

It needs a merchant account that does not exist yet. Nothing below is in the
repository, and no key may ever be committed (see `docs/ops/secrets.md`).

What the owner must provide, for each network to be offered, or once for an
aggregator that covers all three:

- Sandbox API credentials (client id and secret or API key) and the merchant
  or shortcode the payments are made to.
- How callbacks are authenticated: a webhook signing secret, or the
  provider's public key or IP list.
- Sandbox test phone numbers and the amounts that make a payment succeed or
  fail.
- Confirmation that the provider supports refunds (reversals) by API, with an
  idempotency key or our own reference.
- A public HTTPS host for the callback URL, for example staging:
  `https://<staging host>/api/v1/payments/webhooks/<provider>`.

Then:

1. Implement `PaymentGateway` for the provider: `initiate`, `parseCallback`
   (authenticate, and return the amount and currency the provider reports;
   `null` for anything it cannot authenticate), `refund`,
   `name()`, `acceptsPayments(): true`, `isSimulated(): false`.
2. Register it as a value of `PAYMENT_GATEWAY` in `AppServiceProvider`,
   reading its credentials from config, keeping the simulated gateway
   unreachable outside local and testing.
3. Put the sandbox credentials in the staging server's secrets (not in git),
   set `PAYMENT_GATEWAY=<provider>`, and register the callback URL with the
   provider.
4. Check `GET /api/v1/customer/payment-options` shows the networks with
   `simulated: false`, and the app shows no demo notice.
5. Place an order with a sandbox number; confirm the restaurant does not see
   it until the sandbox payment succeeds, then sees it.
6. Place one and do not pay; after the timeout it is cancelled.
7. Pay one, cancel it; confirm one refund in the provider's dashboard and the
   payment `refunded`.
8. Replay a callback, and send one with a wrong amount; neither is applied.
