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

## Not yet seen

These scans were written while GitHub Actions was unavailable for the
repository (billing). The Trivy file scan and the image and chart checks
were run locally and are clean apart from the entry above; Trivy's
vulnerability database, Semgrep's rules and osv.dev could not be reached
from the development machine, so the **first nightly run is the first real
result** for the dependency, image, CodeQL and Semgrep scans. Triage its
findings into fixes or entries above.
