# Portals design, December 2026: "the pass"

The owner's verdict on the restaurant portal and the admin console: *"not acceptable UI/UX, coming from 1990,
appearing AI generated."* He is right about why. The current look is the default SaaS kit:
- the Untitled-UI grey palette (`#101828`, `#475467`, `#667085`, `#f7f8fa`) used by thousands of templates;
- every page chopped into identical white rounded cards with the same soft shadow;
- ALL-CAPS labels ("LIVE ORDERS", "DELIVERED TODAY") above big numbers;
- an eyebrow word above each title ("Overview" over "Gombe");
- meta strings glued with middle dots ("2 items · 64 600 FC · Customer: … · Driver: …");
- a system font with no character;
- and pages that are raw forms. The menu page is a stack of text boxes, selects and "Save" buttons.

This document replaces `portal-design.md` as the rules for both portals.

## Subject, audience, job

TastyLife is food delivery in Kinshasa.
- **Restaurant portal:** used by owners and kitchen staff on a tablet or phone propped up in a busy
  kitchen, and by owners on a laptop at night. Its job is to keep orders moving and the menu right.
- **Admin console:** used by the operations team all day on a laptop. Its job is to spot what is going
  wrong (late orders, no driver, stuck deliveries, unhappy customers) and fix it fast.

The world it comes from is the **kitchen pass**: the counter where tickets hang on a rail, food is called,
and a driver picks up. That is where the look comes from: paper tickets, a steel counter, heat when
something is late, green when it is ready.

## Tokens

### Colour (light)

| Name | Hex | Use |
|---|---|---|
| Steel | `#EEF1EF` | page background: the counter. Cool, slightly green grey. Never cream. |
| Paper | `#FFFFFF` | surfaces: tickets, panels, tables. |
| Cast iron | `#17201B` | text and the dark rail (sidebar on admin). A green-black, not `#111`. |
| Saffron | `#FF9930` | brand (the logo orange). The one button that moves work forward, and "you are here". Text on it is cast iron. |
| Tomato | `#CC3A1F` | late, failed, refused, destructive. |
| Basil | `#1E7B4F` | ready, paid, open, done. |

Supporting values (derived; do not invent others):

```
--tl-page:#EEF1EF; --tl-surface:#FFFFFF; --tl-surface-muted:#F5F7F6;
--tl-border:#DDE2DF; --tl-border-strong:#C5CCC8;
--tl-text:#17201B; --tl-text-muted:#4A5550; --tl-text-subtle:#6B7671;
--tl-brand:#FF9930; --tl-brand-hover:#F2861A; --tl-brand-soft:#FFF1DF; --tl-brand-text:#8A4300; --tl-on-brand:#17201B;
--tl-success:#1E7B4F; --tl-success-soft:#E7F4EC;
--tl-warning:#A85B00; --tl-warning-soft:#FFF4E0;
--tl-danger:#CC3A1F; --tl-danger-soft:#FDECE8;
--tl-info:#2F5DA8; --tl-info-soft:#EAF0FA;
```
Dark (admin "night shift" and the restaurant portal when the device is in dark mode):
```
--tl-page:#101512; --tl-surface:#18201B; --tl-surface-muted:#1F2823;
--tl-border:#2A352F; --tl-border-strong:#3A4740;
--tl-text:#ECF1EE; --tl-text-muted:#AEB9B3; --tl-text-subtle:#8A958F;
--tl-brand:#FF9930; --tl-brand-soft:#3A2810; --tl-brand-text:#FFB866; --tl-on-brand:#17201B;
--tl-success:#4CC38A; --tl-success-soft:#173326; --tl-warning:#F0A43A; --tl-warning-soft:#3A2A12;
--tl-danger:#FF6B4F; --tl-danger-soft:#3D1D16; --tl-info:#7FA6F0; --tl-info-soft:#1A2640;
```
Colour means one thing everywhere: saffron = act / here, basil = good, tomato = wrong or late,
amber = careful, blue = information. Nothing else gets colour. No gradients.

### Type

- **Instrument Sans** (variable, `@fontsource-variable/instrument-sans`): every interface word. Compact,
  calm, readable at 13–15 px, with tabular figures for money and times (`font-variant-numeric: tabular-nums`
  on every number column, timer and total).
- **Bricolage Grotesque** (variable, `@fontsource-variable/bricolage-grotesque`): only for page titles,
  order numbers on tickets, and the few big numbers. It is the personality; use it sparingly.
- Scale (px): 12 / 13 / 14 / 15 (owner body) / 17 / 20 / 24 / 32. Admin body 14, owner body 15
  (tablets at arm's length). Weights: 400, 500, 600 only.
- Sentence case everywhere. **No all-caps labels**, no letter-spaced eyebrows, no word above a title.
- Self-hosted through the packages above (imported in each app's root layout), with `font-display: swap`.

### Shape and depth

- Corners have a hierarchy: 6 px controls and chips, 10 px panels and table containers,
  14 px side sheets and dialogs, **3 px tickets** (paper is nearly square).
- Borders do the work. No shadow on resting surfaces. A shadow only on things that float:
  menus, popovers, side sheets, dialogs, a ticket being dragged.
- Spacing on a 4 px grid; page gutter 24 px desktop, 16 px tablet, 12 px phone.

### Motion

Only in answer to a person or to something new: a new order slides onto the rail with one short pulse of
saffron on its edge (and the sound); a side sheet slides in; a saved row flashes basil once. Nothing
animates on page load. `prefers-reduced-motion` turns it all off.

## Layout

### Restaurant portal

```
┌──────────────┬───────────────────────────────────────────────────────────┐
│ TastyLife    │ Burger Lab ▾  Gombe ▾        [● Open  ▾]  Busy +15 min   🔔  DK │
│              ├───────────────────────────────────────────────────────────┤
│ Orders    3  │  New (1)        Cooking (2)      Ready (0)     With driver │
│ Menu         │ ┌──────────┐   ┌──────────┐                   ┌──────────┐ │
│ Hours        │ │#DEMO02 4m│   │ ...      │                   │ ...      │ │
│ Offers       │ │2× Cheese │   │          │                   │          │ │
│ Reviews      │ │ no onion │   └──────────┘                   └──────────┘ │
│ Money        │ │[Accept 15']│                                              │
│ Reports      │ └──────────┘                                              │
│ Settings     │                                                           │
└──────────────┴───────────────────────────────────────────────────────────┘
```
- **Side rail with words**, not unlabelled icons. Grouped as Service (Orders, Menu, Hours, Offers,
  Reviews) / Business (Money, Reports, Integrations) / Settings (Listing, Staff, Account). It collapses to
  a bottom bar on phones.
- **Store status is the first control in the top bar**: one button showing Open / Busy (+N min) / Paused
  until …, opening a small menu. Restaurants use it all service long.
- **Orders = the pass.** Four lanes (New, Cooking, Ready, With driver). Each order is a **ticket**: paper
  white, 3 px corners, a perforated top edge (CSS), the order number in Bricolage, a large live timer that
  turns amber then tomato as it runs late, items as "2 ×  Cheese Burger" with options and notes indented
  under them, and one full-width button for the next step ("Accept · 15 min", "Ready", "Handed to
  driver"). The prep time is a stepper on the New ticket. This is the memorable element of the restaurant
  portal; everything else stays quiet.
- **Today** (home): what needs you now (new orders, sold-out dishes, papers expiring) first; then today's
  sales against the same day last week; then best sellers *with dish photos*. No row of four stat cards.
- **Menu = a catalogue, not a form.** Categories on the left (reorder by dragging). Dishes as rows:
  56 px photo, name, short description, price (tabular), an availability switch. Clicking a dish opens a
  **side sheet** editor (Details, Options, Availability and branch prices, Photo). Bulk actions in a bar
  that appears when rows are selected.
- Lists and tables: real tables with sticky headers, right-aligned numbers, row click to open a side
  sheet. Filters as a quiet row of chips above the table.
- Forms: one column, labels above fields, help under the field, errors in tomato under the field, the
  save button at the bottom-right of the form section, "Saved" confirmed in place.

### Admin console

```
┌────────┬────────────────────────────────────────────────────────────────────┐
│ ▣ TL   │ ⌘K Search orders, people, restaurants…          Kinshasa ▾  19:42 Kinshasa  AT │
│ (dark  ├────────────────────────────────────────────────────────────────────┤
│  rail) │ 42 in flight · 3 late · 1 no driver · 18 drivers online · 2 open cases │ ← one strip, not cards
│ Live   ├──────────────────────────────────┬─────────────────────────────────┤
│ Orders │ Needs action (sorted by urgency) │  live map                        │
│ Deliv. │ ▸ TL-8812  no driver 6 min  [Reassign] │                           │
│ People │ ▸ TL-8790  late 12 min  [Call] │                                   │
│ Rest.  │ ...                              │                                 │
│ Money  │                                  │                                 │
│ Growth │                                  │                                 │
│ Setup  │                                  │                                 │
└────────┴──────────────────────────────────┴─────────────────────────────────┘
```
- **A cast-iron rail** (dark sidebar) with words, grouped: Live (Overview, Live map, Support chat) /
  Orders & delivery / People (Customers, Drivers, Team) / Restaurants / Money / Growth (Vouchers,
  Marketing, Messages) / Setup (Zones, Pricing, App settings, Status page, Push health, Emails, Network).
  Only the pages the role can open.
- **Overview = the control room.** One thin status strip across the top (counts as text, each a link,
  tomato when bad), then the **Needs action** queue as the main thing (each row: what is wrong, how long,
  the one action), with the live map beside it. KPIs and charts move to Reports.
- Every list is a dense table (36 px rows), sticky header, filters as chips, row → side sheet with the
  details and actions, so the person never loses their place.
- ⌘K command bar opens anything: an order number, a phone number, a restaurant, a page.

## Writing on screen

Plain verbs, sentence case, the user's words (see `docs/product/status-words.md` for order states).
Buttons say what happens ("Accept order", "Mark ready", "Reassign driver"); the confirmation uses the same
words ("Order accepted"). Empty states say what to do next. Errors say what went wrong and how to fix it.
Numbers: "64 600 FC", times "19:42 Kinshasa" where the viewer may be elsewhere.

## Quality floor

Keyboard focus visible (2 px saffron outline, 2 px offset). Contrast AA at least. Works at 360 px wide
(phone), 768 (tablet in a kitchen), 1440 (laptop). Touch targets 40 px on the restaurant portal.
Reduced motion respected. English and French for every word.
