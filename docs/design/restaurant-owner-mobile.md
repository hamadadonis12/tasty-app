# Restaurant-owner portal — mobile design proposal (Group 5)

**Status: proposal, not implemented.** Presented for approval before any code,
per the agreed process. Backend is out of scope; everything below assumes the
order/menu APIs of a later phase and is specified so the UI can be built
against a stub today.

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
- Selection persists across screens and app launches (one source of truth in
  state, mirroring the address work).
- "All branches" is **read-only** — aggregate reporting only. Any edit control
  is hidden, not disabled-with-tooltip, because a bulk edit across branches is
  a different and riskier feature.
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
- Three states, not two: **Available**, **Out of stock (today)** — auto-clears
  at next service — and **Hidden** — stays off until re-enabled.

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

- Entered by long-press on a card, or "Select" in the overflow.
- Destructive or wide-reaching actions (86 an entire category, price change)
  confirm with an explicit count: "Mark 14 items unavailable?"
- Undo for 10 seconds on every bulk write.

## 5. Unsaved-change protection

- Edits are staged per screen; a sticky footer shows "3 unsaved changes —
  Save / Discard".
- Leaving the screen, switching branch, or backgrounding prompts. `PopScope`
  intercepts the system back gesture.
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

Same data, same state, one breakpoint at `kMinOperationalWidth` (900) reusing
the constant the gate already uses — no second breakpoint system.

## Open questions for approval

1. **Staged vs immediate edits** (§5) — is the split right, or should price
   edits also apply immediately with undo?
2. **"All branches" read-only** — acceptable for v1, or is cross-branch bulk
   availability needed on day one?
3. **Out of stock (today)** — should it auto-clear at midnight, at the next
   opening time, or only manually?
4. **Offline** — is queue-and-sync required for v1, or is "fail and retry"
   acceptable while the backend lands?
