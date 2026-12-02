# Phase 5 — Restaurant Owner portal

A **new** `apps/owner` Next.js 16 app. `apps/restaurant` was a 136-line Flutter
placeholder, not a production owner web app, and §3 forbids promoting a
Flutter gallery to the final portal. It has since been removed (tracker NF-118).

Stack matches `apps/admin`: Next.js 16 App Router, React 19, TypeScript,
Tailwind v4, plus `packages/design-tokens-web` and the generated
`packages/types`. Data through TanStack Query against `/api/v1` with Sanctum
cookie auth.

**Responsive from phone to desktop. No device gate** — §11 is explicit, and
this is the opposite of the Admin portal's rule.

## The branch selector

Global, persistent, and the source of scope for every page.

- Lists every branch the owner can access, each with open/closed state and a
  live order count.
- Selection persists **per account** (`tastylife.owner.branch.<userId>`), so
  switching accounts cannot inherit the previous one.
- On load the stored id is validated against `/owner/restaurants`. A deleted
  or newly inaccessible branch falls back to the first available branch and
  says why in a dismissible notice — never a silent switch, never an empty
  screen.
- **All branches** is read-only aggregate reporting. Every create, edit and
  destructive control is *absent* in that mode, not merely disabled, and the
  server rejects a write with an aggregate scope regardless.
- Switching branches with staged edits opens a confirmation naming the
  unsaved items; cancel keeps both the edits and the current branch.
- Logout and account switch clear the stored selection.

## Editing model

Two deliberately different behaviours, because the risk differs:

| Change | Behaviour |
|---|---|
| Availability (available / out of stock until next opening / hidden) | saves immediately; the card shows Saving → Saved, or Failed with Retry; reversible, so it offers Undo |
| Name, description, price, modifiers | staged until **Save**; card marked "Not saved yet"; a sticky summary bar counts unsaved items and offers Save all or Discard |

Navigation and branch switching are blocked by confirmation while staged edits
exist. Offline writes **fail visibly** — no silent queue in v1, per §11, so an
owner is never told a price changed when it did not.

Destructive or irreversible actions (deleting a category, hiding an item with
live orders) require typed confirmation.

## Pages

Dashboard (orders, revenue, alerts) · Orders by status · Order detail ·
Kitchen stage control (accepted → preparing → ready only) · Menu categories ·
Menu items with image upload and modifiers · Availability and inventory ·
Opening hours and temporary closure · Staff and permissions · Reports.

## Driver visibility

After assignment only, and only: display name, vehicle type and plate, pickup
ETA, delivery stage. Contact appears solely if the masking adapter is
configured; otherwise the UI says masked contact is unavailable rather than
revealing a number. There is no driver list, no driver search, no assign or
replace control, and no endpoint behind them.

## Tests

Vitest + Testing Library, Playwright for the flows that cross pages.

Role-based navigation · branch list and switching · a stored branch that no
longer exists · all-branches hiding every edit control · unsaved-change
protection on navigate and on branch switch · category and item editing ·
availability save, failure, retry and undo · order list and detail · kitchen
stage transitions · the driver panel showing only the five permitted fields
and nothing when unassigned · loading, empty, error and offline states ·
keyboard-only traversal of the selector, tables and dialogs · layouts at
375 px, 768 px and 1280 px.
