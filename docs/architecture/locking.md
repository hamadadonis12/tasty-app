# Row locks: dispatch and orders (audit G-97)

Dispatch and order handling lock the same rows: a delivery, its order, the
offers on it and the drivers involved. Two requests that take the same locks
in opposite orders can each hold one and wait for the other; PostgreSQL then
breaks the deadlock by failing one transaction (SQLSTATE 40P01), and that
person sees a server error.

## What went wrong

| Path | Locks taken, in order (before) |
|---|---|
| Driver accepts an offer (`OfferAcceptance::claim`) | offer row (conditional update) → delivery → order (moves to dispatched) → other offers, driver |
| Order cancelled (`OrderStateMachine::transition` to cancelled) | order → deliveries → offers → drivers |

A driver tapping Accept while the restaurant (or the "not accepted in time"
job, or an admin) cancelled the same order: acceptance held the delivery and
waited for the order; cancellation held the order and waited for the
delivery. `tests/Feature/Dispatch/AcceptVersusCancelTest.php` reproduces it
deterministically against the old code (each side pauses just after its
first lock) and gets `40P01 deadlock detected`.

## The rule now

**Delivery rows first (by id), then the order, then offers, then drivers.**

| Path | Locks taken, in order |
|---|---|
| Accept (`OfferAcceptance::claim`) | delivery → offer → driver → order |
| Cancel order (`OrderStateMachine::transition`, cancelled) | live deliveries (by id) → order → offers → drivers |
| Driver advances a stage (`DeliveryStateMachine::advance`) | delivery → order (picked up / delivered) |
| Admin cancels a delivery | delivery → driver → order |
| Admin reassigns a delivery | delivery → order (its domain event, review F8) → driver |
| Handover completion (`HandoverService`) | delivery → order |
| Kitchen moves an order (accepted, ready...) | order only |
| Payment started (`PaymentService::start`) | order → payment |
| Provider callback (`PaymentService::applyCallback`); a success releases a held order (RM-21) | order → payment |
| Order cancelled with a payment (`PaymentService::orderCancelled`) | (deliveries →) order → payment; the refund is asked of the provider after commit |
| Refund marked as paid back by hand (`PaymentService::refundedByHand`, NF-151) | order → payment (it took the payment first, which could deadlock with a provider callback or a cancellation) |
| Any payment status move (`PaymentService::move`, e.g. pending → processing after the provider answered, expiry, refund) | order → payment (review F8) |
| Writing a domain event about an order, its delivery or its payment (`DomainEvents`) | the order row, after whatever the caller already holds (delivery or order); keeps one order's events in commit order for the outbox relay (review F8) |

Because every path that touches both a delivery and its order takes the
delivery first, two of them on the same order queue behind each other on the
delivery row instead of crossing.

Lock scope also shrank where it was free to: drivers racing for the same
delivery used to be stopped by the partial unique index
`one_accepted_offer_per_delivery` *after* both had written; they now queue on
the delivery row and the loser reads its offer as superseded without
writing. The index stays as the final guarantee.

## Remaining known pair

KYC suspension (`KycService::decide`) locks the driver, expires their offers
and then reassigns their delivery (delivery lock). Acceptance by that same
driver at the same moment takes delivery → driver. Both must concern the
same driver at the same second, and the outcome of the failed side is the
one wanted anyway (the suspended driver does not get the delivery), so it is
left as is and noted here.

## Rules for new code

- Take locks in the order above. If a path needs the order and its delivery,
  lock the delivery first, even if it only reads it.
- Keep calls to other services (SMS, push, HTTP) out of locking transactions;
  realtime pushes already run after commit.
- Every database session has `lock_timeout` (5 s) and, for web requests,
  `statement_timeout` (15 s), so a lock problem fails fast rather than
  piling requests up.
- A new path that locks both deliveries and orders gets a case in
  `AcceptVersusCancelTest`.
