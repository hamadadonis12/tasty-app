# Baseline — `driver-backend-portals-demo`

Recorded before any development on this branch.

- **Starting commit:** `1add084fed1da7ec2b472e3acf4504b21ba70b79`
  (`build(customer): set build number 3 for the internal TestFlight build`, 2026-09-22)
- **Branched from:** `frontend-stabilization`
- **Branch:** `driver-backend-portals-demo`
- **Customer freeze:** preserved. No file under `apps/customer/` is touched by
  this baseline. The freeze record in `customer-demo-status.md` still stands.

## Test baseline

| Suite | Command | Exit | Result |
|---|---|---|---|
| Customer | `flutter test` in `apps/customer` | 0 | 117 passed |
| Driver | `flutter test` in `apps/driver` | 0 | 1 passed |
| Restaurant (Kitchen OS) | `flutter test` in `apps/restaurant` | 0 | 1 passed |
| Design tokens | `flutter test` in `packages/design-tokens` | **1** | **1 failed** (pre-existing) |
| API | — | — | **cannot run** (no PHP toolchain, see below) |
| Admin | — | — | no test script defined |

`customer-demo-status.md` records 83 passing at the freeze point; the suite has
since grown to 117. Both numbers are from `flutter test`; nothing regressed.

### Pre-existing failure — `packages/design-tokens`

`test/theme_test.dart: TastyTheme returns a valid theme` fails because
`google_fonts` is asked for `Inter-Bold` before the test binding exists:

> Binding has not yet been initialized. […] In a test, one can call
> `TestWidgetsFlutterBinding.ensureInitialized()` as the first line in the
> test's `main()`.

This predates the branch. It is a one-line fix in the test, but it is not part
of this work; it is recorded here so it is not later mistaken for a regression.

## Analyzer baseline

| Package | `flutter analyze` |
|---|---|
| `apps/customer` | 76 issues |
| `apps/driver` | 5 issues |
| `apps/restaurant` | 0 issues |
| `packages/design-tokens` | 0 issues |

## Toolchain available on this machine

| Tool | Status |
|---|---|
| Flutter 3.44.7 | present |
| Node 26.7.0 / npm 11.19.0 | present |
| Homebrew 6.0.21 | present |
| pnpm (declared `packageManager`) | **missing** |
| PHP 8.3 | **missing** |
| Composer | **missing** |
| PostgreSQL | **missing** |
| Redis | **missing** |
| Docker / Colima / Podman / OrbStack | **missing** |
| `apps/api/vendor/` | **not installed** |

The Laravel backend cannot be installed, migrated, seeded, served or tested
until at least PHP, Composer, PostgreSQL and Redis are available.
