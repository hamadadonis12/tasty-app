# Phase 7 — Integration, seeding, demo and CI

## Local stack

`brew`-installed PostgreSQL 17 and Redis are the primary path on this machine;
`docker-compose.yml` is provided as the portable alternative, per §21.

One entry point — `scripts/demo-up.sh`:

1. verify PHP, Composer, PostgreSQL, Redis and the H3 library, naming anything
   missing instead of failing obscurely
2. create the database, migrate, run `php artisan demo:seed --fresh`
3. start `php artisan serve`, both Next.js dev servers, the queue worker
4. print every URL and the demo accounts

`scripts/demo-reset.sh` re-seeds without restarting. The Driver app is started
separately with `flutter run` because it needs a device or simulator target.

`.env.example` in `apps/api`, `apps/admin` and `apps/owner`, all with empty
placeholders. The shared demo password comes from `DEMO_PASSWORD`, defaulting
to a visibly demo-only value. No real credential is committed anywhere.

## Seed — `php artisan demo:seed`

Idempotent and repeatable; `--fresh` drops first.

One TastyLife administrator · one Burger Lab owner · **Burger Lab with two
branches** (Gombe and Limete, in different H3 cells) · Shawar'Mama as the
comparison restaurant, with N'ice Cream and Chocolate Sarayi present for
Explore · multiple categories and items per restaurant, including one
available, one out-of-stock-until-next-opening and one hidden · **three
Tasty-managed drivers**: approved and online, approved and offline, KYC
pending · driver locations in three distinct H3 cells at different ring
distances from the Gombe branch · one order `ready` and awaiting dispatch ·
one delivery mid-flight · one completed delivery with exactly one earnings
row · one manual Explore promotion for Burger Lab · audit entries covering a
KYC decision, a restaurant status change and a promotion change.

Branding reuses the existing four storefronts. **Customer catalogue images and
demo prices are not modified** — §17. The seeder reads them; it does not write
them.

## Realtime

Redis pub/sub where available; `GET /api/v1/events?since=` polled at 3 s
otherwise. Reconnection refetches the authoritative resource rather than
replaying events, so no surface holds stale state after a drop. The demo
deliberately exercises the fallback.

## The §18 walkthrough

`docs/demo/walkthrough.md` gives each of the 26 steps an exact action and an
expected result, with the two-driver race (step 17) run as two browser/API
clients rather than described. It is also automated as
`tests/Feature/DemoWalkthroughTest.php`, so the steps are a passing assertion
and not a script that prints "success".

Verification evidence required before the word "demo-ready" is used:
migrations applied cleanly, every suite green **by exit code**, the walkthrough
passing end to end, and screenshots of the major flows.

## CI — `.github/workflows/ci.yml`

PostgreSQL and Redis service containers.

| Job | Runs |
|---|---|
| `api` | Pint, `php artisan test`, migration check |
| `web` | ESLint and `tsc --noEmit` for `apps/admin`, `apps/owner`, `packages/types` |
| `web-test` | Vitest and Playwright for both portals |
| `driver` | `flutter analyze`, `flutter test` |
| `customer` | `flutter analyze`, `flutter test` — the freeze is a CI guard, not a promise |
| `secrets` | Gitleaks over the full history |

Flutter iOS and Android builds are **not** claimed in CI. There is no Android
SDK on the development machine (`customer-demo-status.md` §2) and no signing
material in the repository, so no platform build is asserted unless one
actually ran.

## Closing the recorded blockers

`docs/qa/backend-blockers.md` is updated at the end with evidence, not
intention:

| Blocker | Closed by |
|---|---|
| 1 — orders not synchronized | the order state machine and shared event stream; the walkthrough test |
| 2 — OTP is not verification | real OTP lifecycle, expiry and rate limits; the demo provider is labelled simulated |
| 3 — payments are labels | **not closed.** Out of scope for this work and stays open. |
| 4 — delivery PIN insecure | server-generated Argon2id codes, attempt limits, audit, and the log-assertion test |
| 5 — dispatch hard-coded | H3 dispatch, eligibility, ranking, atomic offers |
| 6 — KYC hard-coded | KYC state from the backend, admin-reviewed |
