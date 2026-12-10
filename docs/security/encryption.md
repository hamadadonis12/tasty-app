# Encryption and hashing: what is protected, and how

The owner's security review (tracker G-71): every secret and every piece of
personal data the platform keeps, how it is protected at rest and in
transit, which key protects it, and how that key is changed. Kept up to date
with every new column that holds something about a person or a secret
([data-protection.md](../ops/data-protection.md) is the overview,
[data-retention.md](../ops/data-retention.md) says how long each is kept).

## The keys

| Key | Setting | Protects | Where it lives | Rotation |
|---|---|---|---|---|
| Application key | `APP_KEY` (old ones in `APP_PREVIOUS_KEYS` during a change) | Every encrypted column and file below, sessions, signed links | `deploy/.env` (or its SOPS form), the settings backups | [Below](#changing-app_key) |
| Fingerprint key | `BLIND_INDEX_KEY` (old one in `BLIND_INDEX_PREVIOUS_KEY` during a change) | The keyed fingerprints that let an encrypted phone number be found | Same place; created by `deploy/release.sh` if missing. **Never the same as `APP_KEY`**: the two change separately, and one leaking does not give the other | [Below](#changing-blind_index_key) |
| Backup key (age) | `BACKUP_AGE_RECIPIENTS` (public half only) | Nightly backups leaving the server | Public half in the settings; private half in the password manager and on paper, never on the server | [disaster-recovery.md](../ops/disaster-recovery.md) |
| Point-in-time key (OpenPGP) | `PITR_PGP_PUBLIC_KEY` (public half only) | WAL files and base backups in the bucket | As the backup key | [disaster-recovery.md](../ops/disaster-recovery.md) |
| Database certificate | The `postgres-tls` volume | Connections to PostgreSQL | Made on the database's first start (`deploy/postgres/tl-entrypoint.sh`) | Delete `server.key` and `server.crt` in the volume and restart postgres |

Losing `APP_KEY` makes every encrypted column unreadable; losing
`BLIND_INDEX_KEY` makes every phone number unfindable (nobody could sign in
by phone until `privacy:encrypt-contacts --rotate` is run with a new one -
the numbers themselves can still be read). Both are in every settings
backup (`deploy/backup.sh`), which is why a restore checks `APP_KEY` first.

## Hashed (cannot be read back by anyone)

| What | Where | How |
|---|---|---|
| Passwords | `users.password` | **Argon2id** (`config/hashing.php`: 64 MB, 4 passes). Accounts made before keep their bcrypt hash until their next sign-in, when it is replaced (`LoginController`). Tests use bcrypt with 4 rounds for speed |
| Sign-in codes (SMS) | `otp_codes.code_hash` | Same hasher; five attempts, five minutes |
| Handover codes | `handover_codes.code_hash` | Same hasher |
| Two-step recovery codes | inside `users.two_factor_recovery_codes` | Each code hashed, and the list then encrypted (`encrypted:array`) |
| Partner API keys | `partner_api_keys.key_hash` | SHA-256 of a 40-character random secret (a slow hash adds nothing to a random key); only the last four characters kept to show |
| Sign-in tokens (apps and portals) | `personal_access_tokens.token` | SHA-256 (Sanctum); the token is shown once |
| Password reset and invitation links | `password_reset_tokens` | Hashed by Laravel's broker |
| IP addresses in the audit archive | archive files | A keyed fingerprint (HMAC with `APP_KEY`) |

## Encrypted in the database (readable only with `APP_KEY`)

Laravel's encryption (AES-256-CBC with an HMAC), through a model cast, so
the application reads plain values and a copy of the database alone is
noise.

| What | Column | Cast | Found by |
|---|---|---|---|
| Phone numbers of customers, drivers and staff | `users.phone`, `customers.phone` | `App\Casts\EncryptedText` | `phone_hash` (below) |
| Phone numbers waiting for a code or an unfinished sign-up | `otp_codes.phone`, `pending_registrations.phone` | `EncryptedText` | `phone_hash` |
| Saved addresses: street, building, flat, floor, landmark, directions | `customer_addresses.address`, `building`, `unit`, `floor`, `landmark`, `instructions` | `EncryptedText` | Never searched |
| Each order's copy of the delivery address: the same parts | inside `orders.address_snapshot` | `App\Casts\EncryptedAddressJson` (each part encrypted inside the JSON) | Never searched |
| An unfinished sign-up's address | inside `pending_registrations.address` | `EncryptedAddressJson` | Never searched |
| Two-step secrets | `users.two_factor_secret` | `encrypted` | - |
| Two-step recovery codes (hashed, then encrypted) | `users.two_factor_recovery_codes` | `encrypted:array` | - |
| Where each identity document is stored (the path names the driver) | `driver_documents.file_path` | `encrypted` | - |
| Partner webhook signing secrets | `partner_webhook_endpoints.secret` | `encrypted` | - |
| Email, phone and name values in audit entries | inside `audit_logs.before` / `after` | `App\Casts\AuditDetails` (values only; the keys stay so the database can remove them after 90 days) | - |
| Sessions (Redis) | - | `SESSION_ENCRYPT=true` in production | - |

### Phone numbers: found without being readable

A phone number must still be found by value: signing in, sign-in codes,
"is this number already taken?", support searching for a customer. The
ciphertext differs every time it is written, so beside each number is
`phone_hash`: an HMAC-SHA256 of the number in its one canonical shape
(E.164, `+243...`), keyed with `BLIND_INDEX_KEY`
(`App\Support\Security\BlindIndex`). The same number always gives the same
fingerprint; without the key, the fingerprint says nothing about the number.
One account per number is enforced by a unique index on `users.phone_hash`
and `customers.phone_hash`.

What it costs: a number can only be matched **whole**. Support finds a
customer by their full number (it already worked that way, NF-169), and now
staff and drivers too; "numbers containing 1234" is gone. Every lookup goes
through `wherePhone()` (`App\Models\Concerns\HasEncryptedPhone`); a plain
`where('phone', ...)` never matches.

### Adding another encrypted, searchable column (the pattern)

For a mobile-money number, an email, any value that must be encrypted and
still found by exact match (the payout accounts of G-121 should follow it):

1. A text column for the value with the `EncryptedText` cast, and a
   `char(64)` column for its fingerprint, indexed (unique if it must be).
2. Normalise the value to one canonical shape, then
   `BlindIndex::of('<kind>', $normalised)` on save and
   `whereIn('<x>_hash', BlindIndex::candidates('<kind>', $normalised))` to
   look up (both keys during a rotation). `<kind>` keeps the fingerprints of
   different kinds of value apart.
3. Add the table to `privacy:encrypt-contacts` so existing rows are
   encrypted and the column is covered by `--rotate`.
4. Add it to the table above.

### Why not the email addresses, and what stays readable on purpose

- **Emails** are not encrypted yet. A staff or owner email is the sign-in
  name, the password-reset and invitation address, checked for uniqueness by
  the validator (`unique:users,email`) and searched by part in the admin
  console (trigram index). Encrypting them means the pattern above in every
  one of those places and losing the "part of an address" search. Customers'
  emails are contact details only. Next candidate for the pattern.
- **The map point** (`lat`, `lng`) and its H3 cell, the **commune** and
  **neighbourhood** of addresses: dispatch, delivery zones and the
  `customer_addresses` checks compute with them inside the database, and
  reports group by area. They say where a delivery went, to a street block
  at best; the street, building, flat and directions are encrypted.
- **Names** of customers and drivers: searched by part in the admin console.
- **Restaurant addresses and phone numbers**: business details, shown to
  every customer.

## Encrypted files

| What | Where | How | Served |
|---|---|---|---|
| Driver identity documents | `documents` disk | Encrypted with `APP_KEY` before storing (`Crypt::encryptString`), random file name | Only through the admin API, to administrators with `drivers.kyc.review`, each opening audited, `Cache-Control: no-store`; deleted a set time after the review (`drivers:prune-documents`) |
| Proof-of-delivery photos | `documents` disk | Re-encoded (no EXIF or GPS), then encrypted | Signed links that expire after 5 minutes |
| Failed-delivery photos | `documents` disk | Encrypted | Admin API only, each opening audited |

The `documents` disk is private (never a public URL). If it is moved to S3,
also switch on the bucket's own server-side encryption; the files are
already encrypted before they leave the API.

## Backups

| What | How |
|---|---|
| Nightly dump, stored files, settings | Encrypted with **age** to the team's public key before leaving the server (`deploy/offsite.sh`); on the server, a root-only folder |
| Point-in-time copies (WAL files, base backups) | Encrypted with **OpenPGP** to a public key by WAL-G (`deploy/postgres/tl-walg.sh`) |

The server can write both and read neither.

## In transit

| Link | Protection |
|---|---|
| Browsers and phones to the platform | HTTPS only (Caddy, automatic certificates); `Strict-Transport-Security: max-age=31536000; includeSubDomains` on every site |
| Portal cookies | `httpOnly`, `secure` in production, `SameSite=strict` for the session and sign-in challenge, `lax` for the branch and language choices |
| API session cookie (not used for sign-in; tokens are) | `secure` in production, `httpOnly`, `SameSite=lax`, encrypted |
| API, workers, migrations to PostgreSQL | TLS 1.2+ (`ssl=on`), `DB_SSLMODE=require`. The certificate is self-signed: it stops listening on the network, not a machine pretending to be the database. For that, put a certificate signed by your own CA in the `postgres-tls` volume and set `DB_SSLMODE=verify-full` and `DB_SSLROOTCERT=<the CA file inside the containers>` |
| Postgres exporter | `sslmode=require` |
| Redis | Password required (`REDIS_PASSWORD`, compose refuses to start without it), private Docker network, not published. Not TLS: Redis supports it (`--tls-port` and certificates on the server, `'scheme' => 'tls'` in the `redis` connections of `config/database.php`) - worth it once the stack spans more than one machine |
| Kafka | Private Docker network, not published, PLAINTEXT. It carries ids and amounts, no contact details. Before Kafka runs on other machines: SASL_SSL listeners and `KAFKA_*` credentials in the API and the push service |
| Push service to Firebase and Huawei | HTTPS |
| Off-site bucket | HTTPS; the content is encrypted before it is sent |

## Changing APP_KEY

Every value encrypted with the old key must be re-encrypted before the old
key is removed, or it becomes unreadable for good.

1. Generate: `echo "base64:$(openssl rand -base64 32)"`.
2. Set `APP_PREVIOUS_KEYS=<the current key>` and `APP_KEY=<the new key>`;
   release. Everything keeps working: Laravel reads with either key and
   writes with the new one.
3. Re-encrypt: `deploy/tl exec app php artisan privacy:encrypt-contacts --rotate`.
   In batches, safe to stop and run again. It covers phone numbers,
   addresses, two-step secrets and recovery codes, document paths and
   webhook secrets. (Audit entries are append-only and keep their old key:
   their personal values are removed after 90 days anyway - keep the old key
   in `APP_PREVIOUS_KEYS` for those 90 days.) Files on the documents disk
   are not re-encrypted by this command; they keep needing the old key until
   they are deleted by their retention rule.
4. Remove `APP_PREVIOUS_KEYS` once the 90 days have passed and the last
   backup made with the old key has expired (35 days); release.

## Changing BLIND_INDEX_KEY

1. Generate: `openssl rand -hex 32`.
2. Set `BLIND_INDEX_PREVIOUS_KEY=<the current key>` and
   `BLIND_INDEX_KEY=<the new key>`; release. Lookups try both.
3. `deploy/tl exec app php artisan privacy:encrypt-contacts --rotate`
   recomputes every fingerprint with the new key.
4. Remove `BLIND_INDEX_PREVIOUS_KEY`; release.

## Checks

- `php artisan privacy:encrypt-contacts --check`: how many phone numbers and
  addresses are still plain (0 after the first deploy; the hourly run sweeps
  up any a container of the previous release wrote during a deploy).
- Tests: `tests/Feature/System/ContactEncryptionTest.php`,
  `SecretsAtRestTest.php`, `PersonalDataEncryptionTest.php`;
  `deploy/tests/compose-test.sh` (database TLS, session encryption, Redis
  password).
