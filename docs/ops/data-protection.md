# Personal data (audit G-71)

What personal data TastyLife holds, where, for how long, how it is protected,
and what a person can ask for. How long each kind is kept, and the code that
enforces it, is in [data-retention.md](data-retention.md); this page is the
overview. Reviewed with every new feature that stores something about a
person.

## What is stored, where

| Whose | What | Where | Protection at rest | Kept |
|---|---|---|---|---|
| Customers | First and last name, phone, email | `customers` | Disk encryption (below); the phone is the sign-in identity, so it must stay searchable | While the account exists; removed when the customer deletes it |
| Customers | Saved addresses, delivery instructions, map point | `customer_addresses` | Disk | Same |
| Customers | Delivery address of each order | `orders.address_snapshot` | Disk | With the order; reduced to the commune when the account is deleted |
| Customers | Payment: method and last 4 digits only, never a full number | `payments` | Disk | With the order (accounts) |
| Customers, drivers | Sign-in codes | `otp_codes` (hashed) | Hash | 1 day |
| Customers | Unfinished sign-ups | `pending_registrations` | Disk | 2 days |
| Staff, drivers | Name, email, phone, password | `users` | Password: bcrypt hash; **two-step secret and recovery codes: encrypted** (APP_KEY) | While the account exists |
| Drivers | Identity documents (ID card, licence, insurance, photo) | Files on the `documents` disk | **Files encrypted** with APP_KEY; **their storage paths encrypted** in `driver_documents.file_path` (this change); never on a public URL; only administrators with `drivers.kyc.review` | Replaced files deleted at once; see data-retention.md |
| Drivers | Positions while online | `driver_locations` (partitioned by day) | Disk | 30 days |
| Drivers | Handover attempts with their IP | `handover_attempts` | Disk | 90 days after the delivery |
| Everyone | Phone model, system and push token | `device_tokens` | Disk | Removed at sign-out, account deletion, or when the push provider says the token is dead |
| Everyone | Who did what (the audit log), with IP address | `audit_logs` | **Email, phone and name values in the details encrypted** (APP_KEY, this change); append-only, protected by the database | IP and personal values removed after 90 days; the entry after 2 years (then only in the signed archive, which never holds them) |
| Everyone | Sessions, rate-limit counters, queued jobs | Redis | Password, private network only | Minutes to days |
| Everyone | Container and application logs | Loki, `storage/logs` | Server disk | 30-31 days. The API does not log request bodies, passwords, codes or tokens |
| Everyone | All of the above | Nightly backups | **Encrypted (age) before leaving the server**; on the server, root-only folder | 14 days on the server, 35 off it |
| Everyone | Errors | Sentry (when configured) | Sentry's | 90 days (Sentry's default); the phone apps send no user id, phone or request data |

### Encryption at rest

- **Disk**: the VPS provider's volume encryption where offered; the
  provider's staff and its other customers are the threat this covers.
  Hostinger VPS disks are not encrypted by default - **to decide**: move to a
  provider with encrypted volumes, or LUKS on a second disk holding
  `/var/lib/docker/volumes`.
- **Column level** (Laravel's encrypted casts, keyed by `APP_KEY`): two-step
  secrets and recovery codes; personal values in audit details
  (`App\Casts\AuditDetails`: the keys stay so the database can still remove
  them after 90 days; only the values are encrypted); driver document paths.
  Someone with a copy of the database but not `APP_KEY` cannot read them.
- **Not column-encrypted, on purpose**: customer and staff phone numbers and
  emails (they are how people sign in and are looked up by value; encrypting
  them needs a searchable keyed hash beside each - a larger change, listed
  below), addresses (shown to restaurants and drivers for every order).
- **Backups**: encrypted to a public key; the private key is not on the
  server ([disaster-recovery.md](disaster-recovery.md)).
- **In transit**: HTTPS everywhere outside the server; inside, a private
  Docker network.

## What a person can ask for

| Request | Customers | Drivers | Restaurant staff, administrators |
|---|---|---|---|
| See their data (export) | From the app (`GET /customer/account/export`: profile, addresses, orders, loyalty). Recorded in the audit log | By email to support; an administrator assembles it (profile, documents list, deliveries, earnings). **Not self-service yet** | By email to support |
| Correct it | In the app (profile, addresses) | In the app (profile); documents re-uploaded | Their portal profile |
| Delete it | From the app, confirmed by an SMS code (`AccountDeletion`): name, phone, email, addresses, codes, phones and sessions removed; orders kept without identity (restaurants' and drivers' accounts must still add up) | By email to support; an administrator suspends the account and removes the documents. **Not self-service yet** | An administrator removes the account (admin console > Accounts) |

Requests by email are answered within 30 days and logged in the admin
console's audit trail.

## Access

- Administrators see personal data only through the admin console, each
  area behind its own permission (`drivers.kyc.review` for identity
  documents); administrative changes and customer data exports are audited.
- Restaurants see what they need to prepare and hand over their own orders,
  never other restaurants' customers.
- Drivers see the delivery address and a masked customer number, only for
  the delivery they carry, only until it is delivered.
- Two-step sign-in is required for administrators
  (`TWO_FACTOR_REQUIRED_FOR_ADMINS`, with an optional grace period).
- The servers: SSH keys of named people only ([server-setup.md](server-setup.md)).

## A breach

Treat a suspected leak of personal data as SEV1
([incident-response.md](incident-response.md)). The owner decides within 24
hours, with legal advice, who must be told: the people affected, and the
authority where the law requires it (in the DRC, Law 20/017 on
telecommunications and ICT; for any EU customer, the GDPR's 72 hours).
Rotate every secret that could have been read ([secrets.md](secrets.md)).

## Still to do

- Self-service export and deletion for drivers.
- Searchable encryption (a keyed hash beside an encrypted value) for phone
  numbers and emails, if the threat model comes to include a stolen
  database without its key.
- Disk encryption on the production server (above).
- A written legal basis and privacy notice per country, reviewed by counsel.
