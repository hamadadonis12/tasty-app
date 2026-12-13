# Help from the order

A customer reports a problem with a finished order from the app (package
"After ordering", item 2). Small, clear problems are made good at once;
everything else becomes a support case.

## What the customer does

From the tracking screen or the order page: **Get help with this order**.

1. What went wrong: Missing item, Wrong item, Late, Never arrived, Charged too
   much, Food quality. (Late and Never arrived are not offered for an order
   collected at the restaurant.)
2. For a problem about dishes, which ones and how many.
3. A comment, and up to three photos (camera or gallery). Words are required
   on every report; for a missing or wrong dish the ticked dishes count as
   the words. A restaurant's dispute needs a description too.
4. **Send**. The answer is shown at once: "We have added 30 points (3 000 FC)
   to your account", "We are refunding 3 000 FC to the mobile money account you
   paid with", or "Our team will look at it and reply by 20:15". When support
   decides a case, the customer gets a notification.

## Photos

- Checked on arrival (JPEG, PNG or WebP, at most 8 MB and 16 megapixels),
  re-encoded so hidden data (GPS position, camera) is removed, and stored
  encrypted on the private disk.
- The customer sees them through links that work for 5 minutes; support opens
  them through the console, and each view is on the audit log.
- Deleted 90 days after the case is closed (`disputes:prune-photos`, daily
  at 03:35 UTC; `RETENTION_DISPUTE_PHOTOS_DAYS`), never while it is open.

## Automatic resolution

Console > Disputes > **Automatic resolution rules**. Starting values are in
`apps/api/config/support.php`; changes are stored in the platform settings and
recorded in the audit log with what they were before.

- The switch, and per kind of problem: automatic or not, up to how much (FC),
  made good as points or a refund (a cash order always gets points), whether
  the amount is taken from the restaurant's next statement, and whether a
  photo is required. "Never arrived" always goes to a person.
- Per customer: how many problems and how much can be settled automatically
  in 24 hours.
- Fraud checks: enough delivered orders first, reported within so many hours
  of delivery, no open risk flag on the customer, and not too many problems in
  30 days. Over that number the customer is also flagged for the risk team
  (rule `repeated_claims`), whatever the other rules say.
- A second report from the customer on the same order always goes to a
  person, with the first one beside it.

The amount is what the chosen dishes cost when ordered. Every check and its
answer is kept on the dispute and shown to support, so "why was this not
settled?" always has an answer. A settled problem closes its support case; a
refund is flagged for finance like one decided by support.

## Refunds on one order

What is given back on one order can never add up to more than the order
cost. Each refund (by support or by the automatic rules) counts every earlier
refund and points settlement on the order, and a payment already given back in
full; the console says how much is left ("At most 19 585 FC can still be
given back"). The dispute page lists every other report on the order, the
money already given back, whether it is a repeat complaint, and when the
driver entered the customer's handover code.

Rejecting a dispute needs a note: the restaurant or the customer is told why.

## How the customer gets a refund

Once support resolves a report with a refund, the customer sees under My
cases and on the order page how much, how and by when:

- **Paid by mobile money**: back to the same account. Finance gives it back
  from the flagged payment (Finance > Payments owed back). Promised within
  `SUPPORT_REFUND_MOBILE_MONEY_DAYS` days (3 by default).
- **Paid in cash**: there is no account to refund. The customer is told
  "our team will call you and send it by mobile money" within
  `SUPPORT_REFUND_CASH_DAYS` days (2 by default). The person who resolves the
  dispute calls the customer, sends the money by mobile money and notes the
  transfer reference on the dispute. The console reminds them on the dispute
  page. There is no separate list of cash refunds to pay yet: finance finds
  them as resolved disputes with a refund on cash orders.
- **Points** (automatic rules): already in the customer's account.

A refund support decides is always taken off the restaurant's next
statement; an automatic one only when its rule says so. The restaurant sees
it on the order page and in Payments ("5 000 FC will be taken off your next
statement").
