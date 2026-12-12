# Data retention and backups

What TastyLife keeps, for how long, and why. Each period below is enforced in
code, not by policy alone — the "Enforced by" column says where.

## Personal data

| Data | Kept | Enforced by | Why this long |
| --- | --- | --- | --- |
| One-time sign-in codes (hashed; the phone number encrypted) | 1 day | `OtpCode::prunable()`, daily `model:prune` | A code lives five minutes; a day covers the lockout and abuse investigation |
| Abandoned signups (name, email, phone, address; phone and street encrypted) | 2 days | `PendingRegistration::prunable()` | The person never became a customer |
| A customer's account: name, phone, email, saved addresses, codes, sessions, phones (push registrations) | Until the customer deletes it from the app (confirmed by an SMS code) | `AccountDeletion`: removes them at once, keeps the orders with the customer row renamed "Deleted customer", reduces each past order's address copy to the commune, marks the account deleted so it cannot be reinstated | Orders must still add up for restaurants and drivers; nothing in them says who the person was |
| A driver's identity documents (ID card, licence, insurance, photo) - the files | Rejected or replaced: 30 days after the decision. Approved: while the driver works under them; 90 days after one expired, or 90 days after the driver was turned down or their account deleted. Waiting for review: kept | Daily `drivers:prune-documents` (`config/retention.php`: `RETENTION_DRIVER_DOCUMENTS_REJECTED_DAYS`, `_EXPIRED_DAYS`, `_ENDED_DAYS`). A replaced document waiting for review is deleted at once (`DriverDocuments::upload`). Each deletion is in the audit trail | Long enough to answer "why was I refused?" and to check a renewal; the record of what was sent and how it was decided stays, without the file |
| A restaurant's papers (RCCM, Id.Nat, NIF, owner's ID, health permit) - the files | Refused or replaced: 30 days after the decision. Approved: while the restaurant works under them; 90 days after one expired, or 90 days after the restaurant closed. Waiting for review: kept | Daily `restaurants:documents` (`RestaurantKyc::prune`; `config/retention.php`: `RETENTION_RESTAURANT_DOCUMENTS_REJECTED_DAYS`, `_EXPIRED_DAYS`, `_ENDED_DAYS`). A replaced paper waiting for review is deleted at once. Each deletion is in the audit trail | As for drivers' papers (close-out A5). The row - type, number, decision and reason - stays without the file |
| Payout accounts of drivers and restaurants (number encrypted, masked label in the clear) | While the account exists; each change is a new row | Not pruned | Proof of where each payment went |
| Consent records (what a customer, driver or owner agreed to, in which wording, where and when) | Until the account is deleted | Erased at once by the customer's own deletion (`AccountDeletion`), and daily for any account marked deleted (`privacy:sweep-consents`) | They are the proof that consent was given or withdrawn (close-out A6, docs/compliance/drc-data-protection.md) |
| Driver position history | 30 days | `locations:partitions`, hourly - drops whole days; `DriverLocation::prunable()` | Enough to investigate a disputed delivery; beyond that it is a record of where a person was |
| Each driver's current position | While the account exists | Never pruned | It is what dispatch uses and what the console shows as "last seen" |
| Realtime notifications | 3 days | `RealtimeEvent::prunable()` | They only ever say "refetch"; a client away longer refetches anyway |
| Idempotency keys (request hashes and replayed responses) | 2 days | `IdempotencyKey::prunable()` | A retry arrives within minutes |
| Unused checkout quotes | 1 day after they expire | Daily `orders:prune-quotes` (`QuoteBook::prune`) | A quote is good for minutes |
| Sign-in tokens | 30 days from issue | `sanctum.expiration`, daily `sanctum:prune-expired` | A lost phone stops working on its own |
| Password reset links | 1 hour | `auth.passwords.users.expire` | Long enough to open an email |
| Account invitations | 3 days | `auth.passwords.invites.expire` | The person invited did not ask for the email |
| IP addresses and email, phone and name details in audit entries | 90 days (`AUDIT_PERSONAL_DATA_DAYS`, never under 30) | Daily `audit:anonymise`; the database allows only that change | Long enough to investigate abuse. The entry itself stays; the archive never receives these fields (the IP becomes a keyed fingerprint) |
| Handover code attempts (with the driver's IP address) | 90 days after the delivery ends | `HandoverAttempt::prunable()` | Disputes about a delivery are raised within weeks |
| Proof-of-delivery photos (the hand-over, or the order at a customer's door) | 90 days after the delivery ends (`RETENTION_DELIVERY_PROOF_PHOTOS_DAYS`), longer only while a dispute about the order is open | Daily `deliveries:prune-proof-photos` deletes the file and empties `deliveries.proof_photo_path`; the time it was taken and removed stay | Answers "was it delivered?" while that can still be asked. Stored re-encoded (no EXIF, so no GPS position), encrypted on the private documents disk, and shown only through signed links that expire after 5 minutes (`HANDOVER_PROOF_PHOTO_LINK_MINUTES`) |
| Photos of failed deliveries (the driver's evidence) | 90 days after the report (same setting), longer while the report is open or the order has an open dispute | The same daily `deliveries:prune-proof-photos` (`FailedDeliveries::pruneEvidence`); the report stays | Same reason. Encrypted on the private documents disk; opened only by administrators, each opening audited |
| Photos a customer added to a problem report (plan S2) | 90 days after the report is resolved or rejected (`RETENTION_DISPUTE_PHOTOS_DAYS`); never while it is open | Daily `disputes:prune-photos` deletes the file and empties `dispute_photos.path`; the row stays with `removed_at` | Answers "what was wrong?" while the report can still be asked about. Stored re-encoded (no EXIF), encrypted on the private documents disk; the customer sees their own through signed links that expire after 5 minutes (`SUPPORT_DISPUTE_PHOTO_LINK_MINUTES`), administrators through the console, each view audited |
| Domain events waiting for Kafka or partner webhooks (`outbox_messages`) | Published: 72 hours (`OUTBOX_KEEP_PUBLISHED_HOURS`), and, while partner webhooks are on, not before the webhook reader has taken them. Failed for good ("dead"): until an operator sends them again or removes them | `OutboxRelay::prune`, run by `outbox:relay` | They carry ids and amounts, no names or contact details; kept long enough to investigate a missed message |
| Partner webhook deliveries (what was sent, the answer) | 30 days (`PARTNER_WEBHOOK_KEEP_DAYS`), sent or given up | `WebhookSender::prune`, run by `partners:webhooks` | Long enough for a partner to ask what they were sent |
| Application logs (files in `storage/logs`, warnings file) | 30 days | `LOG_DAILY_DAYS=30` in `deploy/compose.yml` (14 outside it); `alerts.log` 30 days | The API does not log request bodies, passwords, codes, tokens or phone numbers in full |
| Container logs in Loki (with monitoring on) | 31 days | `retention_period: 744h`, `deploy/monitoring/loki/loki.yml` | As above |
| Docker's own container logs | 5 files of 10 MB per container | `x-logging` in `deploy/compose.yml` | Only until Loki or a person has read them |

## Business records

| Data | Kept | Why |
| --- | --- | --- |
| Orders, order items, deliveries, driver earnings, loyalty ledger | Indefinitely | Receipts, payouts and tax. Hard deletes are refused by foreign keys; restaurants, branches and menu items are soft-deleted so history keeps resolving. The street and directions in each order's address copy are encrypted (G-71) |
| Audit log | 2 years in the database (`AUDIT_RETENTION_DAYS`, never under 1), then only in the signed archive | Who did what. Nothing in the application can edit it; `audit:prune` (monthly) removes only days already archived and past the period, and keeps any day that was not archived; personal details go after 90 days (above) |
| Audit archive (one signed file per day, `audit_archive` disk) | Indefinitely - nothing deletes it | Written daily by `audit:archive`, checked daily by `audit:verify`. It never holds the personal details removed after 90 days |
| Driver offers, dispatch runs and the reasons drivers were passed over | 90 days after the delivery ends (`config/retention.php`) | Enough to answer "why did nobody get this order"; beyond that they only grow |
| Failed queue jobs | 7 days | Investigation |

## Not yet covered

- **Drivers deleting their own account.** Not self-service: a driver asks
  support, an administrator suspends the account, and the documents follow
  the rule above once the account is deleted or the driver turned down.
- **Dead outbox messages** stay until an operator acts on them
  (docs/ops/runbooks.md); they hold no contact details.

## Backups

| | |
| --- | --- |
| Taken by | `deploy/backup.sh` (cron from the Ansible playbook) — `pg_dump` custom format, the stored files and the settings; `scripts/ops/backup.sh` for machines outside the Docker stack |
| How often | Daily |
| Kept | 14 days on the server (`KEEP_DAYS`, `/var/backups/tastylife`, root-only); 35 days off it (`OFFSITE_KEEP_DAYS`, or the bucket's own lifecycle rule) |
| Where | Off the server, when the bucket is set: encrypted with age to the team's public key by `deploy/offsite.sh`, then copied to an S3-compatible bucket in another region ([disaster-recovery.md](disaster-recovery.md)) |
| Restored by | `deploy/restore.sh` — into a new database, verified, then switched with the old one kept (deploy/README.md) |
| Tested by | `scripts/ops/restore-drill.sh` — restores the newest dump into a scratch database and compares row counts with the source; `deploy/offsite-drill.sh` for the off-site copy; `deploy/pitr.sh drill` for point-in-time recovery |
| Drill | Monthly, and after any change to the backup script |

The restore drill has been run against the demo database: every table
restored, including the partitioned position history.

A daily `pg_dump` loses up to a day of orders if the database is lost between
backups. Point-in-time recovery (`deploy/pitr.sh`, tracker G-68) brings that
down to about 5 minutes once switched on: every change is copied, encrypted,
to the off-site bucket, with a base backup each night; the 14 newest base
backups and the changes since the oldest are kept (`PITR_KEEP_FULL`). It is
off until the bucket and its key exist ([disaster-recovery.md](disaster-recovery.md)).

Every copy that leaves the server is encrypted before it leaves: the nightly
backups with age, the point-in-time copies with OpenPGP, both to a public
key whose private half is not on the server.
