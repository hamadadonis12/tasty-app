# Restaurant-owner portal — mobile design proposal (Group 5)

**Status: APPROVED 2026-09-13, with the decisions and revisions recorded
below.** Backend is out of scope; the UI is built against a replaceable
repository contract (`OwnerRepository`) with a mock implementation.

## Scope

The owner portal is **mobile-first and never gated**. An owner must be able to
run the business from a phone: menu availability, orders, promotions and
multiple branches. This is the opposite of Admin and Kitchen OS, which stay
laptop/tablet-landscape only (≥900px).

Screens in scope: Inventory Levels, Menu Management, Staff & Kitchen Analytics.
Today all three are compressed desktop tables and fail every viewport.

## 1. Global branch selector

A single persistent control, because every screen is scoped to one branch and
acting on the wrong branch is the most expensive mistake available.

```
┌─────────────────────────────────────────┐
│  ☰   Gombe  ▾            ● Open   ⋯     │   <- app bar, all owner screens
└─────────────────────────────────────────┘
        │ tap
        ▼
┌─────────────────────────────────────────┐
│  Switch branch                          │
│  ─────────────────────────────────────  │
│  ● Gombe            12 live · Open      │
│  ○ Kasa-Vubu         3 live · Open      │
│  ○ Limete            0 live · Closed    │
│  ─────────────────────────────────────  │
│  ○ All branches      15 live  (read-only)│
└─────────────────────────────────────────┘
```

- Lives in the app bar on every owner screen; the current branch is always
  visible, never implicit.
- Selection persists across screens and app launches, and is **validated on
  launch**: if the branch no longer exists or the owner has lost access, it
  falls back to their first accessible branch and says so.
- "All branches" is **read-only** — aggregate reporting only. Edit controls
  are hidden and a persistent banner reads "Choose a branch to make changes."
  Cross-branch bulk editing is a separate, riskier feature and is not in v1.
- Switching branch with unsaved edits triggers the guard in §5.

## 2. Menu and inventory as cards, not tables

Phone (<600px): one card per item. Tablet/desktop (≥900px): the existing table,
which is genuinely better for scanning 200 items with a mouse.

```
┌─────────────────────────────────────────┐
│ ▢  Poulet Moambe              $12.50  ⋮ │
│    Signature Plates                     │
│    ● In stock · 24 left                 │
│    [ Available  ●──○ ]                  │
└─────────────────────────────────────────┘
```

- Leading checkbox appears only in selection mode (§4).
- Availability toggle is on the card — the single most frequent action, so it
  must never be behind a tap-through.
- `⋮` opens edit, price change, stock adjustment, 86 for today.
- Rows expand in place for detail rather than pushing a new route, so the
  owner keeps their place in a long list.

## 3. Availability toggles — optimistic with rollback

Flipping availability is the core interaction and happens on a phone in a busy
kitchen, on bad connectivity.

- Toggle applies **optimistically** and shows a quiet inline "Saving…".
- On failure it reverts, marks the card, and offers Retry. No snackbar-only
  failure: a dismissed snackbar must not be the only record that the dish is
  still live.
- Three states, not two: **Available**; **Out of stock until next opening** —
  clears at the branch's next scheduled opening, or requires manual
  restoration when the branch has no valid schedule; and **Hidden**, which
  stays off until re-enabled.

## 4. Bulk actions

```
┌─────────────────────────────────────────┐
│ ✕  3 selected              Select all   │
├─────────────────────────────────────────┤
│            … cards with checkboxes …    │
├─────────────────────────────────────────┤
│  [ Mark available ]  [ 86 today ]  [ ⋮ ]│   <- sticky action bar
└─────────────────────────────────────────┘
```

- Entered by a visible **Select** action in the app bar; long-press on a card
  is an additional shortcut, never the only way in.
- Destructive or wide-reaching actions (86 an entire category, price change)
  confirm with an explicit count: "Mark 14 items unavailable?"
- **Undo (10s) only for reversible availability changes.** Destructive or
  financial bulk actions confirm first and then report what happened — an undo
  affordance on an irreversible action is a lie.

## 5. Unsaved-change protection

- Edits are staged per screen; a sticky footer shows "3 unsaved changes —
  Save / Discard".
- Prompts on navigating away, switching branch, or discarding — via
  `PopScope` for the system back gesture. **Backgrounding never prompts:** the
  draft is saved locally and restored when the owner returns.
- Toggles in §3 are **immediate**, not staged — they are the fast path.
  Staging applies to price/name/description edits. Mixing the two silently is
  the main usability risk here and is worth a design review of its own.

## 6. Mobile staff view

Staff & Kitchen Analytics becomes a stacked summary rather than a dense grid:

1. Shift summary — on duty now, covers, average prep time.
2. Per-person cards — name, role, covers, average prep, trend arrow.
3. Alerts — late tickets, long prep outliers.

Charts collapse to a single sparkline per metric on phones; the full grid
returns at ≥900px.

## 7. Desktop / tablet equivalents

| Surface | Phone | ≥900px |
|---|---|---|
| Branch selector | App-bar dropdown | Persistent left-rail section header |
| Menu / inventory | Cards | Table (current layout, fixed) |
| Bulk actions | Sticky bottom bar | Toolbar above the table |
| Staff | Stacked cards | Grid + charts |
| Unsaved changes | Sticky footer + PopScope | Same footer, plus beforeunload on web |

Same data, same state, switching at `kOwnerDesktopBreakpoint` (900). This is
deliberately a *separate* constant from `kMinOperationalWidth`: that one means
"gated below this width", and the owner portal is never gated. They happen to
share a value today and must be free to diverge.

## Approved decisions (2026-09-13)

1. **Staged vs immediate edits — proposed split approved.**
   Availability toggles apply immediately. Name, price, description, photos,
   modifiers and category stay staged behind Save. Immediate actions must show
   **Saving / Saved / rollback / Retry**, and the difference between "already
   live" and "not saved yet" must be *visually obvious*, not implied.

2. **All branches — read-only for v1.**
   Shows aggregate orders, availability, revenue and branch status. Editing
   requires selecting a single branch. No cross-branch bulk availability yet.
   A persistent banner reads **"Choose a branch to make changes."**

3. **Out of stock — resets at the branch's next scheduled opening, not
   midnight.** A restaurant trading past midnight must never have products
   silently reactivate mid-service. The customer-facing label is
   **"Out of stock until next opening."** A branch with no valid schedule
   requires **manual** restoration and says so.

4. **Offline — fail-and-retry for v1.**
   Cached data stays viewable. Menu, price, stock and availability writes are
   **not** queued. A persistent offline banner shows and write controls are
   disabled with a clear explanation. Queue-and-sync waits for backend
   idempotency, versioning and conflict resolution.

## Approved revisions to the proposal

- **Breakpoint:** use a separate neutral `kOwnerDesktopBreakpoint`. Do **not**
  reuse `kMinOperationalWidth` — that constant means "gated below this", and
  the owner portal is supported at every width and never gated. Same number
  today, different meaning; they must be free to diverge.
- **Selection mode** must have a visible, discoverable **Select** action.
  Long-press stays as a shortcut, not the only route in.
- **Undo is not promised for every bulk write.** Undo applies only to
  reversible availability changes. Destructive or financial changes require
  confirmation up front and report a clear result afterwards.
- **Never prompt while backgrounding.** Drafts are saved locally and restored
  when the owner returns. Prompt only when navigating away, switching branch,
  or explicitly discarding.
- **Persisted branch is validated on launch** — the owner may have lost access,
  or the branch may no longer exist. Fall back cleanly.

## Acceptance criteria

- All three owner screens pass all 45 supported combinations
  (320/390/900/1024/1280 x 1.0/1.3/2.0).
- No owner screen uses a device gate.
- Interaction tests for: branch switching, read-only aggregate mode,
  unsaved-change protection, availability rollback, retry, offline behaviour.
- Mobile cards usable at 320px and 2.0x text scale.
- Desktop tables work at 900, 1024 and 1280px.
- Backend out of scope behind a replaceable repository/mock contract.
