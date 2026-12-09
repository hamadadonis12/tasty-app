# Data retention and backups

What TastyLife keeps, for how long, and why. Each period below is enforced in
code, not by policy alone — the "Enforced by" column says where.

## Personal data

| Data | Kept | Enforced by | Why this long |
| --- | --- | --- | --- |
| One-time sign-in codes (hashed) | 1 day | `OtpCode::prunable()`, daily `model:prune` | A code lives five minutes; a day covers the lockout and abuse investigation |
| Abandoned signups (name, email, phone, address) | 2 days | `PendingRegistration::prunable()` | The person never became a customer |
| Driver position history | 30 days | `locations:partitions`, hourly — drops whole days | Enough to investigate a disputed delivery; beyond that it is a record of where a person was |
| Each driver's current position | While the account exists | Never pruned | It is what dispatch uses and what the console shows as "last seen" |
| Realtime notifications | 3 days | `RealtimeEvent::prunable()` | They only ever say "refetch"; a client away longer refetches anyway |
| Idempotency keys (request hashes and replayed responses) | 2 days | `IdempotencyKey::prunable()` | A retry arrives within minutes |
| Sign-in tokens | 30 days from issue | `sanctum.expiration`, daily `sanctum:prune-expired` | A lost phone stops working on its own |
| Password reset links | 1 hour | `auth.passwords.users.expire` | Long enough to open an email |
| Account invitations | 3 days | `auth.passwords.invites.expire` | The person invited did not ask for the email |
| IP addresses and email, phone and name details in audit entries | 90 days (`AUDIT_PERSONAL_DATA_DAYS`, never under 30) | Daily `audit:anonymise`; the database allows only that change | Long enough to investigate abuse. The entry itself stays; the archive never receives these fields (the IP becomes a keyed fingerprint) |
| Handover code attempts (with the driver's IP address) | 90 days after the delivery ends | `HandoverAttempt::prunable()` | Disputes about a delivery are raised within weeks |
| Proof-of-delivery photos (feature #41: the hand-over, or the order at a customer's door) | 90 days after the delivery ends (`RETENTION_DELIVERY_PROOF_PHOTOS_DAYS`), longer only while a dispute about the order is open | Daily `deliveries:prune-proof-photos` deletes the file and empties `deliveries.proof_photo_path`; the time it was taken and removed stay | Answers "was it delivered?" while that can still be asked. Stored re-encoded (no EXIF, so no GPS position), encrypted on the private documents disk, and shown only through signed links that expire after 5 minutes (`HANDOVER_PROOF_PHOTO_LINK_MINUTES`) |

## Business records

| Data | Kept | Why |
| --- | --- | --- |
| Orders, order items, deliveries, driver earnings, loyalty ledger | Indefinitely | Receipts, payouts and tax. Hard deletes are refused by foreign keys; restaurants, branches and menu items are soft-deleted so history keeps resolving |
| Audit log | 2 years in the database (`AUDIT_RETENTION_DAYS`, never under 1), then only in the signed archive | Who did what. Nothing in the application can edit it; `audit:prune` removes only archived days past the period, and personal details go after 90 days (above) |
| Driver offers, dispatch runs and the reasons drivers were passed over | 90 days after the delivery ends (`config/retention.php`) | Enough to answer "why did nobody get this order"; beyond that they only grow |
| Failed queue jobs | 7 days | Investigation |

## Not yet covered

- **Driver identity documents.** There is no upload yet. When there is, they
  go to a private bucket, are deleted 90 days after a KYC decision is final,
  and are never served from a public URL.
- **Customer account deletion.** Not built. It should remove the customer's
  name, phone, email and addresses and keep their orders anonymised, because
  a restaurant's revenue and a driver's earnings do not stop being true when a
  customer leaves.

## Backups

| | |
| --- | --- |
| Taken by | `scripts/ops/backup.sh` — `pg_dump` custom format |
| How often | Daily |
| Kept | 14 days (`KEEP_DAYS`) |
| Where | `BACKUP_DIR`, which in production must be copied off the host — a versioned bucket in a different region |
| Restored by | `deploy/restore.sh` — into a new database, verified, then switched with the old one kept (deploy/README.md) |
| Tested by | `scripts/ops/restore-drill.sh` — restores the newest dump into a scratch database and compares row counts with the source |
| Drill | Monthly, and after any change to the backup script |

The restore drill has been run against the demo database: every table
restored, including the partitioned position history.

A daily `pg_dump` loses up to a day of orders if the database is lost between
backups. Point-in-time recovery (continuous WAL archiving, or a managed
database's equivalent) is what brings that down to minutes, and is the next
step before real customers depend on this.
