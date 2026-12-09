# Continuous integration (audits G-94, G-165, NF-100)

| Workflow | Runs | Does |
|---|---|---|
| `ci.yml` | Every push and pull request; nightly; by hand | Tests, analysis and builds - **only the parts a change touches** |
| `security.yml` | Pull requests (fast scans); nightly and main (all) | [security-scanning.md](security-scanning.md) |
| `customer-journey.yml` | Nightly; pull requests changing the Customer app; by hand | The Customer app on an Android emulator against a seeded API |
| `images.yml` | Version tags `v*`; called by the staging deploy; by hand | One image per service to `ghcr.io/<owner>/tastylife-*` |
| `deploy-staging.yml` | Pushes to `main` that change something deployable | Images, then a release on staging ([staging.md](staging.md)) |
| `mobile-release.yml` | Tags `customer-v*`, `driver-v*`; by hand | Signed Android builds ([mobile-release.md](mobile-release.md)) |

## Only what changed

The first job of `ci.yml`, "What changed", looks at the files a pull request
(or a branch, against `main`) changes, and each job runs only when its area
did:

| Job | Runs when these change |
|---|---|
| API | `apps/api/**` |
| Driver / Customer app, Android builds | the app, `packages/tastylife_push`, `packages/design-tokens` |
| Driver app against the real API | `apps/api/**`, `apps/driver/**` |
| Admin and owner portals | the portals, `packages/types`, `apps/api/api.json`, the pnpm lock file, `.nvmrc` |
| Push service | `apps/push-notifications/**`, the pnpm lock file |
| Container images | `apps/api/**`, the push service, their Dockerfiles |
| Portal images | the portals, `packages/**`, `deploy/portal.Dockerfile` |
| Platform (ops) | `deploy/**`, `scripts/`, `.github/**`, `docs/ops/**` |
| Secret scan | always |

On `main`, on the nightly run, on a manual run, and whenever `ci.yml` itself
changes, **every job runs**. A skipped job counts as passed for branch
protection; require the jobs by name as usual.

## The platform job

Checks everything under `deploy/` without a server: `bash -n` and shellcheck
on every script; every YAML file parses; the compose files for production,
monitoring and staging (`deploy/tests/compose-test.sh`, which also fails if
anything but Caddy publishes a port); the Ansible playbook (syntax and
`ansible-lint`); the Helm chart (`helm lint`, rendered, `kubeconform`);
Prometheus rules (with unit tests in `alerts.test.yml`) and the Alertmanager
configuration; the real Caddy image (`deploy/tests/caddy-test.sh`); and the
off-site backup round trip with a restore drill
(`deploy/tests/offsite-backup-test.sh`).

## The customer journey on an emulator

`scripts/customer-integration.sh` seeds the demo database, serves the API,
and runs `integration_test/customer_journey_test.dart` on an Android
emulator, which reaches the API at `10.0.2.2` (allowed in plain HTTP by the
debug build only). Screenshots are off in CI (`JOURNEY_SCREENSHOTS=false`).

It runs nightly and on Customer-app pull requests, not on every change: an
emulator job takes 15-25 minutes and it has not yet built a record of
passing reliably (it was written while Actions was unavailable). Make it a
required check once it has passed every night for two weeks.
