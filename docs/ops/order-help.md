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
3. A comment, and up to three photos (camera or gallery).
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

The amount is what the chosen dishes cost when ordered. Every check and its
answer is kept on the dispute and shown to support, so "why was this not
settled?" always has an answer. A settled problem closes its support case; a
refund is flagged for finance like one decided by support.
