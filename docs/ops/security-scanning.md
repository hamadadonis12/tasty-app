# Security scanning in CI (audits G-60, G-77, G-165)

| Scan | Covers | When | Fails on |
|---|---|---|---|
| gitleaks (`ci.yml`, "Secret scan") | Secrets in any commit | Every push and pull request | Any secret |
| Trivy, files (`security.yml`) | Secrets; Dockerfile and Kubernetes chart misconfigurations | Every pull request, nightly | HIGH or CRITICAL |
| Dependency review (`security.yml`) | Lock files a pull request changes (Composer, pnpm, pub), with osv-scanner; plus GitHub's own review when `GHAS_ENABLED=true` | Pull requests that change a lock file | Any known vulnerability not listed in `osv-scanner.toml` |
| `composer audit`, `pnpm audit` (`ci.yml`) | PHP and portal dependencies | When the API or portals change | Any advisory (PHP), HIGH (portals) |
| Trivy, dependencies (`security.yml`) | Every lock file in the repository | Nightly, main | CRITICAL with a fix available |
| Trivy, images (`security.yml`) | The API, nginx, push service, portal and Caddy images as built | Nightly, main | CRITICAL with a fix available |
| CodeQL (`security.yml`) | TypeScript/JavaScript (portals, push service), the workflows themselves | Nightly, main | Any error-level result |
| Semgrep (`security.yml`) | PHP, JavaScript/TypeScript, React, Node, Dockerfiles, secrets | Nightly, main | ERROR-severity results |

The slower scans run nightly rather than on every pull request to keep the
Actions minutes down; a failure there is a SEV3 ticket, or SEV2 for a
CRITICAL in production code.

**GitHub Advanced Security.** The repository is private. CodeQL results and
GitHub's dependency review need Advanced Security to appear in the Security
tab; without it CodeQL still runs, fails the job on errors, and keeps its
results as a run artifact. When the account has it, set the repository
variable `GHAS_ENABLED=true`.

## Accepted risks

Each accepted finding is recorded where its scanner reads it, with the
reason, and listed here.

| Finding | Where recorded | Why accepted | Until |
|---|---|---|---|
| Trivy DS-0002: the Caddy image runs as root | `.trivyignore.yaml` | Caddy binds 80/443 and owns the certificate volume created as root on existing servers; changing user needs that volume re-owned on each server. No application secrets in it; `no-new-privileges` on | The next Caddy upgrade |
| Trivy DS-0002: the PostgreSQL image starts as root | `.trivyignore.yaml` | Only its start-up script runs as root: it makes and re-owns the server certificate in its volume, then the official entrypoint switches to the `postgres` account (gosu) before the database starts. The database itself never runs as root. A `USER` line would stop the certificate being made on a new volume | A CA-signed certificate mounted read-only (docs/security/encryption.md) |
| Trivy DS-0002: the admin VPN image runs as root | `.trivyignore.yaml` | It sets up the WireGuard interface and firewall rules, which need root with `NET_ADMIN` (a non-root user does not get the capability). It holds only the VPN server key and runs nothing reachable but WireGuard and its small name server on the tunnel | — |
| 22 node-tar 7.x advisories (list below) | `pnpm-workspace.yaml` (auditConfig, one comment per entry), `osv-scanner.toml` | All are about unpacking an archive someone else made. tar is used only while the push service's image is built, by the Kafka client's installer (@mapbox/node-pre-gyp) to unpack Confluent's own prebuilt library from its GitHub release; nothing loads tar at run time (the client's runtime code requires only `bindings` and Node's own modules). Every fix is in tar 8, whose `extract()` returns a promise instead of a stream; node-pre-gyp 2.0.3 pipes into it, so forcing tar 8 breaks the install (tried 13 Dec 2026) | @confluentinc/kafka-javascript and @mapbox/node-pre-gyp move to tar 8; review by 31 Mar 2027 |

The minimatch advisories (GHSA-g3hv-75wg-m249, GHSA-c859-jr93-m5j4) that used
to be ignored are fixed instead: minimatch 10, asked for by typescript-eslint,
is raised to 11.0.10 (`overrides` in pnpm-workspace.yaml; same `minimatch()`
function, both portals' lint passes).

`node scripts/ci/check-audit-ignores.mjs` (run by CI beside `pnpm audit`)
fails when an ignored advisory lacks its reason in any of the three places.

The node-tar advisories accepted above:

- GHSA-25mm-r35j-6hgm: UnpackSync never completes sync-stream extraction after any failing entry (PEND/UNPEND imbalance)
- GHSA-mhqm-9wj8-w7r4: Symlink containment bypass via nested symlink + '..' (lexical linkpath check)
- GHSA-jmj2-9c5q-vw73: Symlink linkpath containment bypass via entry paths ending in '/.'
- GHSA-hqgx-p3r3-2cfg: SymbolicLink extraction escapes the extraction directory on non-Windows hosts via a backslash separator differential
- GHSA-gvrf-jx37-rjv5: Symlink linkpath escape check is lexical: '..' after an in-archive symlink creates symlinks outside the extraction directory
- GHSA-6wwr-g865-f46r: Nested symlink target can escape extraction root
- GHSA-4pf9-5fpx-xmr6: Symlink target escapes the extraction directory through an in-archive symlink chain
- GHSA-3wwj-8j6r-q339: Symlink containment bypass via chained symlinks lets tar.x() create links that resolve outside the extraction directory (regression since 7.5.5)
- GHSA-98v3-7xjr-fg83: async extraction deadlocks permanently when an entry's linkpath is a hierarchical relative of its own path
- GHSA-wpwg-r92p-fjjh: Incomplete NUL-byte truncation in ustar, GNU, and PAX names causes name differentials and async crashes
- GHSA-rgjp-p5j7-w36x: parses PAX extended headers by newline-splitting instead of length-delimiting, causing record dropping and forged-field injection
- GHSA-qv2w-fc3h-pm27: Archive framing differential from PAX size still being applied to GNU/PAX meta entries via ReadEntry and related size/precedence inconsistencies
- GHSA-p96f-8xj2-g85p: ReadEntry pending PAX size reapplication permits metadata-body file smuggling 
- GHSA-mpg7-vg3p-wc3m: Newline injection in PAX extended-header records enables entry-attribute forgery (path overwrite → npm postinstall RCE on Windows)
- GHSA-ffhw-4r4q-5cwv: Global PAX extended header injects attacker-controlled linkpath into tar.Parser entries, bypassing strict-mode validation
- GHSA-7c32-79xj-j3jp: A small archive exhausts memory or CPU through path-reservation bookkeeping
- GHSA-72fp-85cc-g945: crashes the process with an uncaught exception on a 4-byte zstd magic header when the Node runtime lacks native zstd
- GHSA-xm6h-2993-3ch9: PathReservations.getDirs() quadratic memory amplification via unbounded symlink linkpath depth — uncatchable OOM process kill
- GHSA-9hmx-4f52-v64x: Decompression within the ratio limit is buffered in memory without backpressure, and zero-size entries queue without bound
- GHSA-9239-v992-p74f: Denial of service via unbounded memory allocation bypassing maxDecompressionRatio
- GHSA-5qxq-cgm8-6j7r: async extract: deep symlink linkpath reaches quadratic getDirs, causing uncatchable heap-exhaustion DoS
- GHSA-343g-5v7x-x325: Uncapped linkpath drives quadratic getDirs in async path reservation causing uncatchable OOM DoS

## Not yet seen

These scans were written while GitHub Actions was unavailable for the
repository (billing). The Trivy file scan and the image and chart checks
were run locally and are clean apart from the entry above; Trivy's
vulnerability database, Semgrep's rules and osv.dev could not be reached
from the development machine, so the **first nightly run is the first real
result** for the dependency, image, CodeQL and Semgrep scans. Triage its
findings into fixes or entries above.
