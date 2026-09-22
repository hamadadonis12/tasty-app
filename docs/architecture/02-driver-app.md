# Phase 4 — Driver Flutter app

`apps/driver` today is one 791-line `main.dart` with a 1-test suite. It is
rewritten, not extended. Two constructs are deleted outright:

- `_triggerSimulatedOffer` (`main.dart:78`, `:402`, `:518`, `:777`) — the app
  assigning work to itself. §7 forbids any such function existing.
- `_demoHandoverCode = '4821'` (`main.dart:744`) and `_validateHandoverCode`
  (`:746`) — on-device comparison of a secret. §9 forbids it.

## Structure

```
lib/
  app/              bootstrap, router, theme, error boundary
  core/             result type, failures, error→message mapping, logger
  domain/           models + repository interfaces (pure Dart, no Flutter)
  data/             ApiClient, DTOs, repository implementations
  features/
    auth/ availability/ offers/ delivery/ handover/ earnings/ history/
  services/         secure token storage, location, realtime, connectivity
  ui/               buttons, status chips, countdown, sheets, empty/loading/error
```

`domain/` never imports Flutter, so the state machine and mapping are unit
testable without a widget pump.

## Rules the app obeys

- **Stage comes from the server.** `DeliveryStage` mirrors the backend's
  eleven values. The app renders `GET /driver/delivery/current`; it never
  advances a stage locally in anticipation of a response.
- **One main action per stage.** Each stage maps to exactly one filled button.
  Everything else is secondary or tertiary. No two filled buttons on a screen.
- **The countdown is read-only.** `Offer.expiresAt` is an absolute server
  timestamp; a `Ticker` renders the remainder. There is no code path that
  writes to it. When it reaches zero the app *asks the server* and shows
  whatever the server says.
- **Errors are mapped, never shown raw.** `core/failures` maps each contract
  code to a driver-readable sentence; an unrecognised code becomes a generic
  retryable message. No exception text, HTTP body or stack reaches the screen.
- **Tokens in `flutter_secure_storage`.** Never `SharedPreferences`.
- **Simulated providers are labelled** using the same honesty pattern as the
  Customer app's `widgets/demo_mode.dart`.

## Screens

Login · session restore · KYC pending/blocked · offline/online toggle ·
location permission and freshness · idle · offer with countdown · accept and
decline outcomes (expired, taken, no longer eligible) · active delivery per
stage · handover code entry · completion · today's earnings · history ·
disconnected · session expired · retryable error · empty and loading.

## The gallery

Any remaining gallery route renders the canonical feature widgets and is
excluded from production navigation behind a compile-time flag. There is one
implementation of each screen; a second copy is a defect.

## Tests

Unit: stage machine; error-code mapping; countdown from a fixed clock; token
storage.
Widget: each screen's loading/empty/error/success; accept, decline, expiry and
taken-by-another-driver; handover success and failure; session expiry
redirecting to login; reconnect refetching rather than replaying.
Layout matrix: 320 px and 390 px × 1.0, 1.3 and 2.0 text scale, asserting no
overflow, every action reachable, 44 px minimum touch targets and a semantic
label on every interactive element — the same harness shape the Customer app
already uses.
Guard tests: a source scan asserting no offer-creating function and no
hard-coded handover constant exist in `lib/`. These fail if the deleted code
ever returns.
