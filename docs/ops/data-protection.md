# Personal data (audit G-71)

What personal data TastyLife holds, where, for how long, how it is protected,
and what a person can ask for. How long each kind is kept, and the code that
enforces it, is in [data-retention.md](data-retention.md); this page is the
overview. Reviewed with every new feature that stores something about a
person.

## What is stored, where

| Whose | What | Where | Protection at rest | Kept |
|---|---|---|---|---|
| Customers | First and last name, phone, email | `customers` | **Phone encrypted** (APP_KEY), found through a keyed fingerprint (`phone_hash`, BLIND_INDEX_KEY); name and email: database access only (below) | While the account exists; removed when the customer deletes it |
| Customers | Dietary preferences and allergies they chose to save (TL-005) | `customers.dietary_preferences`, `customers.avoid_allergens` | Codes only; database access only (below) | While the account exists; emptied when the customer deletes it |
| Customers | Saved addresses, delivery instructions, map point | `customer_addresses` | **Street, building, flat, floor, landmark and directions encrypted**; commune, neighbourhood and map point readable (dispatch and zones compute with them) | Same |
| Customers | Delivery address of each order | `orders.address_snapshot` | **The same parts encrypted** inside the JSON | With the order; reduced to the commune when the account is deleted |
| Customers | Payment: method and last 4 digits only, never a full number | `payments` | Disk | With the order (accounts) |
| Customers, drivers | Sign-in codes | `otp_codes` | Code hashed; **phone encrypted** | 1 day |
| Customers | Unfinished sign-ups | `pending_registrations` | **Phone and street encrypted** | 2 days |
| Staff, drivers | Name, email, phone, password | `users` | Password: **Argon2id** hash; **phone encrypted** (fingerprint for sign-in); **two-step secret and recovery codes: encrypted** (APP_KEY) | While the account exists |
| Drivers | Identity documents (ID card, licence, insurance, photo) | Files on the `documents` disk | **Files encrypted** with APP_KEY; **their storage paths encrypted** in `driver_documents.file_path`; never on a public URL; only administrators with `drivers.kyc.review` | Deleted a set time after the review decision (`drivers:prune-documents`, audited); see data-retention.md |
| Drivers | Positions while online | `driver_locations` (partitioned by day) | Disk | 30 days |
| Drivers | Handover attempts with their IP | `handover_attempts` | Disk | 90 days after the delivery |
| Everyone | Phone model, system and push token | `device_tokens` | Disk | Removed at sign-out, account deletion, or when the push provider says the token is dead |
| Everyone | Who did what (the audit log), with IP address | `audit_logs` | **Email, phone and name values in the details encrypted** (APP_KEY, this change); append-only, protected by the database | IP and personal values removed after 90 days; the entry after 2 years (then only in the signed archive, which never holds them) |
| Everyone | Sessions, rate-limit counters, queued jobs | Redis | Password required, private network only; **sessions encrypted**. A queued SMS job holds the number it texts until sent (minutes) | Minutes to days |
| Everyone | Container and application logs | Loki, `storage/logs` | Server disk | 30-31 days. The API does not log request bodies, passwords, codes or tokens |
| Everyone | All of the above | Nightly backups; point-in-time copies (when switched on) | **Encrypted before leaving the server** (age; OpenPGP for point-in-time); on the server, root-only folder | 14 days on the server, 35 off it; point-in-time: 14 base backups |
| Everyone | Errors | Sentry (when configured) | Sentry's | 90 days (Sentry's default); the phone apps send no user id, phone or request data |

### Encryption at rest

Every protected field, its key and how keys are changed are listed in
[docs/security/encryption.md](../security/encryption.md). In short:

- **Column level** (Laravel's encryption, `APP_KEY`): phone numbers
  (`users`, `customers`, `otp_codes`, `pending_registrations`), the street,
  building, flat, floor, landmark and directions of saved addresses and of
  each order's address copy, two-step secrets and recovery codes, driver
  document paths, partner webhook secrets, and personal values in audit
  details. Someone with a copy of the database but not `APP_KEY` cannot read
  them. Phone numbers are found through a keyed fingerprint
  (`BLIND_INDEX_KEY`, a separate key), so sign-in, codes, uniqueness and
  support search by whole number still work (tracker G-71).
- **Not column-encrypted, on purpose**: emails (the staff sign-in name,
  checked for uniqueness and searched by part - next candidate, the pattern
  is ready), names (searched by part), the map point, commune and
  neighbourhood of addresses (dispatch and delivery zones compute with them
  in the database).
- **Customer emails are not unique, on purpose** (staging report S20).
  Customers sign in by phone; the email is contact details only and is never
  checked. Refusing an address already used would tell anyone whose it is
  (review L8). Several accounts can therefore give the same email; the admin
  console's customer page warns when it does, so staff do not treat the
  email as proof of who owns an account. Staff, owners and drivers sign in
  by email, and theirs are unique.
- **Files**: identity documents and delivery photos are encrypted before
  they are stored.
- **Backups**: encrypted to public keys; the private keys are not on the
  server ([disaster-recovery.md](disaster-recovery.md)).
- **In transit**: HTTPS everywhere outside the server (HSTS); inside, a
  private Docker network, with PostgreSQL connections encrypted
  (`DB_SSLMODE=require`) and a Redis password required.

#### Disk encryption: decided

**Decision (G-71): no full-disk encryption on the current VPS; rely on
column, file and backup encryption.** Reasons:

- What a stolen disk or a careless provider would expose is now encrypted
  anyway: phone numbers, addresses, documents, photos, secrets, backups.
  What is left readable is names, emails, order contents and map points.
- Disk encryption on a rented VPS protects against the provider's staff or a
  disk leaving the data centre. It does not protect against anyone who can
  log in or reach the running server - the key must be in memory for the
  disk to be read - which is where the realistic risk is.
- LUKS on the Hostinger VPS would need the passphrase typed on the console
  at each reboot (or the key stored on the same machine, which defeats it):
  every reboot becomes an outage until someone is at the console.

Revisit when moving provider or to Kubernetes: choose a provider whose block
volumes are encrypted at rest by default (most managed Kubernetes and cloud
providers: AWS EBS, GCP, Scaleway, DigitalOcean volumes), which gives the
protection without the reboot problem.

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
- Two-step sign-in is required for every administrator on staging and
  production; an administrator without it sets it up at their next sign-in
  before the console opens. `TWO_FACTOR_REQUIRED_FOR_ADMINS` and the grace
  period can switch it off or delay it only in local and testing (staging
  report, security checks).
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
- The same keyed-fingerprint encryption for emails
  ([encryption.md](../security/encryption.md), "Why not the email addresses").
- A written legal basis and privacy notice per country, reviewed by counsel.
