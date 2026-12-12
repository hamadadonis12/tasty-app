# Restaurant portal and admin console — the new look

**Status:** built on branch `closeout/portal-redesign` (December 2026). This changes how things look only:
no API change, no change to what any page does, and every existing test still passes.

## Why

The owner said both portals (`apps/owner`, `apps/admin`) looked like a desert: a sand-coloured page
(`#FBF8EF`), cards close to the same colour, and black buttons. Nothing stood out, so the one button that
mattered on a screen did not either. The admin console also had 29 links across the top in three
wrapping rows.

## What we looked at

We read the public pages of the order dashboards restaurants already use. The aim was not to copy a
product. We wanted to find what they have in common.

| Source | What it shows |
|---|---|
| [Deliverect: order management](https://www.deliverect.com/en/order-management) and [Delivery Manager App](https://www.deliverect.com/en-gb/delivery-manager-app) | All orders on **one screen**, whichever app they came from; runs on a **tablet or phone**; **busy mode** and **snoozing** items; the same ticket printed for every order; quick totals (orders, best sellers). |
| [Deliverect on the App Store](https://apps.apple.com/us/app/-/id1462925557) | Built for iPad first. The kitchen sees what to prepare and when. |
| [Storekit: managing live orders](https://storekit.com/docs/guides/orders/managing-live-orders.md) | A list of today's orders with the selected order open beside it; a **status badge** on every row; one button per next step (Accept / Preparing / Ready / Out for delivery / Delivered); a **connection dot** (green = orders arrive by themselves); a new-order sound, with a **yellow "tap to turn on sound" bar** when the browser blocks it. |
| [OrderByte: active orders dashboard](https://orderbyte.gitbook.io/guide/guide-for-restaurants/lets-get-started/active-orders-dashboard) | A row of daily figures at the top (orders, sales, average order, cancelled); **one card per order** with its time, type, driver and customer; a sound that keeps playing for a new order. |
| TryOrder ([company profile](https://startup-seeker.com/company/tryorder~online), [Reachware listing](https://old.reachware.com/marketplace/100)) | A Riyadh ordering platform. Restaurants handle orders from an app, a web page or their till, across several channels and branches. Its public pages **do not show its dashboard**, so we took nothing about the look from TryOrder. We only checked that the features match ours. |

**What they have in common, and what we took:**

1. **A calm, light page with white cards.** Colour is kept for what needs a person. The brand colour is
   not the background.
2. **Live orders sorted by stage, one card per order**, with the next step as a button on the card. Our
   board columns are New, Preparing, Ready and Out for delivery.
3. **A menu down the left, grouped by area**, and a top bar for whatever applies to the whole portal
   (branch, sound, notifications, account).
4. **Built for a tablet** in the kitchen: big targets, nothing that needs a mouse.
5. **Tell the kitchen when sound is off, or when orders stop coming in.** We already did this (G-20,
   NF-120). It stays as it was.

## The design rules (tokens)

All values are CSS variables at the top of `apps/owner/src/app/globals.css` and
`apps/admin/src/app/globals.css`. The two files hold the same block: keep them in step.

| What | Value | Where it is used |
|---|---|---|
| Page | `#F7F8FA` light cool grey | behind everything |
| Cards and panels | `#FFFFFF` with a `#E4E7EC` border, a very light shadow | every card, tile, table, menu |
| Muted panel | `#F2F4F7` | board columns, table headings, hover |
| Text | `#101828` near-black; `#475467` and `#667085` for less important text | everywhere |
| **TastyLife orange** | `#FF9930` (the logo orange used in the apps), near-black text on it | **only** the main button on a screen, the menu entry you are on (pale orange `#FFF4E8` with dark orange text `#9A4A00`), the active tab, and the "New" column of the board |
| Good / careful / wrong / information | green `#067647`, amber `#B54708`, red `#D92D20`, blue `#175CD3`, each with a pale background | badges, notices, errors. Never decoration. |
| Corners | 8 px for buttons and fields, 10 px for small panels, 12 px for cards | via Tailwind's `rounded-lg/xl/2xl` |
| Spacing | steps of 8 px (4 px for tight places) | Tailwind's scale |
| Text sizes | 12 small notes · 14 body (the default) · 16 card titles and big buttons · 20–24 page titles · 30 figures on tiles | |
| Touch targets | at least 44 px tall in the menu, top bar, board and kitchen buttons | |

Why white text is not used on the orange: white on `#FF9930` is too faint to read (about 2:1). Near-black
on it reads easily (about 9:1), and the logo and the apps already pair them that way.

We made `black` in the theme the near-black text colour. That turned the many `text-black/60` and
`border-black/10` in the pages into cool greys without touching each page. Buttons that were black
(`bg-ink text-white`) are now `bg-primary text-on-primary`. Red buttons are unchanged.

### Dark mode

**Admin console: added** in the second round (see "Admin console, second round" below). **Restaurant
portal: not yet.** It still uses white and pale-colour classes directly in many places.

## The frame round every page (app shell)

`src/components/app-shell.tsx` (the same file in both portals):

- **Left menu grouped by area, with icons.** The icons are drawn in `src/components/icons.tsx`, so
  nothing extra is downloaded.
  - Owner: *Service* (Dashboard, Orders) · *Menu* (Menu, Menu extras, Hours, Listing) · *Business*
    (Reports, Payments) · *Settings* (Staff, Setup, Account).
  - Admin: Overview · *Operations* (Deliveries, Orders, Offers to drivers, Failed deliveries, Support) ·
    *Customers and drivers* · *Restaurants* · *Money* · *Growth* · *Platform*.
  - As before, each person only sees the pages their permissions allow.
- **Folds to icons.** The button at the bottom switches between wide and narrow, and this computer
  remembers the choice. If nothing is chosen, the menu starts narrow below 1280 px (kitchen tablets and
  small laptops) and wide above.
- **On a phone** the menu is a drawer, opened from the button at the top left. Escape or a tap outside
  closes it.
- **Top bar:**
  - Owner: branch switcher (works as before, including the unsaved-changes warning), sound on/off (now a
    speaker icon), a **notifications bell** listing the orders waiting to be accepted, and a **user menu**
    (name, role, Account, language, Sign out).
  - Admin: a **search box** that jumps to any page you may open, or searches orders by what you typed
    (it opens the Orders page's existing search, so nothing new is asked of the API). Then the "Live"
    dot, a **notifications bell** (network-access requests waiting, the two-step sign-in reminder) and
    the **user menu** (name, role, Security, language, Sign out).
- Banners stay **under the top bar, full width**: sound blocked, orders waiting, checking failing,
  two-step reminder, network requests.

The owner bell does not ask the API itself. The live alerts (`live-order-alerts.tsx`) already check for
waiting orders and ring. They now also pass their latest list to `src/lib/pending-store.ts`, and the
bell reads it from there. The checking, the ringing, the repeat ring and the tab-title flash are
unchanged.

## Shared pieces restyled

| Piece | Change |
|---|---|
| Buttons | Main: orange with near-black text, darker orange on hover. Others: white with a grey edge. Danger: red, unchanged. Hand cursor on everything you can press. |
| Fields and lists (`input`, `select`, `textarea`) | White, grey edge, orange ring while you type. Checkboxes are orange. |
| Tables (admin `Table`) | Inside a bordered box, grey heading row, light row on hover. |
| Tabs and filter chips | Active one is pale orange. The owner Orders tabs are one segmented bar. |
| Badges (`Pill`) | Pale colour with a thin matching edge: green, amber, red, blue, grey. |
| Cards and KPI tiles (`Card`, `Stat`) | White, 12 px corners, bigger numbers, label in plain case. |
| Empty states (`Empty`) | An icon, a title and a sentence, centred in a dashed box. |
| Errors and notices (`ErrorPanel`, `ReadOnlyNotice`) | Coloured left edge, so they stand out from cards. |
| Loading (`loading.tsx`) | Grey blocks in the shape of a page (`Skeleton`), plus the words for screen readers. They stay still if the device asks for less motion. |
| Toasts and pop-up dialogs | **There are none, on purpose.** Results show beside the button that caused them (see the comments in `ui.tsx` and `stage-actions.tsx`), and those status lines now use the new colours. The only new pop-ups are the menu drawer and the bell and user menus. Confirmations still use the browser's own box. |

## Owner Orders: the live board

On the **Live** tab, orders are now four columns: **New** (placed) · **Preparing** (accepted or
preparing) · **Ready** (ready, or a driver is on the way) · **Out for delivery** (picked up). Which
column an order goes in is decided in `src/lib/order-board.ts` and tested.

- Each card shows the reference, how long ago it was placed, the customer, items and total, the driver
  and the branch (under "All branches"). It also has **the same stage buttons as the order's own page**.
  The buttons still come from the API (`available_stages`), so a tablet on the pass can run the service
  from the board.
- New cards have an orange edge. Inside each column the oldest order is at the top.
- On a landscape kitchen tablet (1024 px) the four columns sit side by side, with the menu folded to
  icons. A portrait tablet shows two, and a phone shows one under the other.
- The sound, the waiting banner, auto-print and the refresh on every check all work as before.
- The other tabs (For later, Delivered, Cancelled) are still lists.

## Screenshots

Taken with Playwright against the demo data (`DemoSeeder`) on a scratch database. Two orders were moved
to "placed" and two to "preparing" so every column has something in it. All are in
[`portal-design/`](portal-design/).

| | Before | After |
|---|---|---|
| Owner dashboard | ![](portal-design/owner-home-desktop-before.png) | ![](portal-design/owner-home-desktop-after.png) |
| Owner orders | ![](portal-design/owner-orders-desktop-before.png) | ![](portal-design/owner-orders-desktop-after.png) |
| Owner orders, tablet 1024 px | ![](portal-design/owner-orders-tablet-before.png) | ![](portal-design/owner-orders-tablet-after.png) |
| Admin overview | ![](portal-design/admin-home-desktop-before.png) | ![](portal-design/admin-home-desktop-after.png) |
| Admin orders | ![](portal-design/admin-orders-desktop-before.png) | ![](portal-design/admin-orders-desktop-after.png) |
| Admin orders, tablet | ![](portal-design/admin-orders-tablet-before.png) | ![](portal-design/admin-orders-tablet-after.png) |
| Admin deliveries | ![](portal-design/admin-deliveries-desktop-before.png) | ![](portal-design/admin-deliveries-desktop-after.png) |

After only: [owner orders on a phone](portal-design/owner-orders-phone-after.png),
[menu drawer on a phone](portal-design/owner-menu-drawer-phone-after.png),
[notifications bell](portal-design/owner-notifications-desktop-after.png).

## Left for later

- Restaurant portal: dark mode, and moving its pages onto shared page parts like the admin console's
  (some pages still set their own title sizes and tiles).
- Restaurant portal charts still use pale orange bars (the admin console's are fixed, below).

## Admin console, second round (December 2026)

Built on branch `closeout/admin-design`. The owner asked for the admin console at an enterprise level.

### The overview is an operations home

The first page now answers "what needs a person right now, and is today normal?"

- **Eight figures**, each with today beside **the same weekday last week, up to the same time of day**
  (so 11:00 today is compared with 11:00 last Wednesday, never with a whole day): orders today, order
  value (orders placed and not cancelled, in the city's own currency), orders in progress, late orders,
  drivers online, average delivery time (placing to delivery), cancelled today and support waiting
  (open cases plus chats waiting). An arrow and a colour say which way it went and whether that is
  good: more orders is green, more cancellations or a longer delivery is red. Late orders get a red
  edge when there are any. Tiles open the page behind them.
- **Orders by hour**: today's bars in blue, last week's same day in grey behind them (the whole day,
  so the rest of today can be read against it). "Show as a table" gives the numbers.
- **Needs action**: every queue waiting for a person, worst first, each a link to its page: late
  orders, orders waiting for a driver, deliveries not moving, till (POS) connections failing, failed
  deliveries, support chats waiting, orders held and risk flags, drivers waiting for verification,
  restaurant papers, driver and restaurant payout accounts, restaurant offers to approve, reported
  reviews, network access requests, restaurant applications, restaurants asking to go live and driver
  documents expiring. Only what the person may open is listed. Queues at zero fold into "N more checked,
  nothing waiting", so the person can see they were checked.
- **Late right now** lists the first five late orders with the reason, as the live map counts them.
- Revenue for 14 days, top restaurants and a short "platform at a glance" row stay below.

**Drivers over their cash limit are not listed**: there is no cash limit for drivers in TastyLife yet
(no such field exists), only the cash each one holds. Adding a limit is a product decision first.

The figures come from one new endpoint, `GET /admin/dashboard/summary` (permission
`admin.dashboard.view`, tests in `tests/Feature/Reporting/DashboardSummaryTest.php`). Till connection
failures are not in it: they belong to the integrations module, which reporting may not read
(`ModuleBoundariesTest`), so the page counts them from `GET /admin/integrations` for people allowed to
open that page. A connection counts as failing when it is live (production, switched on) and a
message to the till was given up on in the last 24 hours, or its address was switched off.

### One layout on every page

Shared parts in `src/components/page.tsx`, `tabs.tsx` and `ui.tsx`, used by **every page under
`(console)`** (each page's own title sizes, chip rows and tiles were replaced):

| Part | What it does |
|---|---|
| `PageHeader` | Breadcrumbs (on record pages), title (24 px), one sentence saying what the page is for, status badges beside the title, the page's actions on the right. |
| `FilterBar`, `FilterField` | The filters of a list in one white bar, sent in the address bar as before (a filtered list can be bookmarked), with "Clear" when a filter is set. |
| `ViewTabs` | Quick views (Waiting / Approved / Rejected, delivery stages, KYC status) as a segmented bar. Replaces the orange chips: orange stays for the main button only. |
| `ActionPanel` | A header button that opens a small panel. The "Download" (spreadsheet) form of each list lives here instead of under the filters. |
| `Table` | The heading row stays in view: long lists scroll inside their box (at most 70% of the screen tall). |
| `Pager` | "Showing 1–25 of 984", previous and next as buttons, page n of m. Keeps the open tab on record pages. |
| `Empty`, `LoadFailure`, `loading.tsx` | Empty states with a sentence; failures say the call failed (never an empty table); loading shows grey blocks in the shape of a page. |
| `SummaryCard` + `Tabs` | Record pages: key facts in a grid at the top, then tabs. The open tab is kept in the address (`#history`), arrow keys move between tabs. |

Record pages with a summary card and tabs: order (details, history, deliveries, calls and chat),
delivery (details, what happened, offers, proof, actions), driver (profile, papers, cash held; a driver
waiting for verification **opens on their papers**), customer (details, orders, points, problems) and
restaurant (branches, people, setup, pictures, status). Problems that need a person (a risk hold, a
driver asking for help, a locked handover) stay above the tabs, never hidden in one.

### Charts

Chart colours are tokens (`--tl-chart-1`, `--tl-chart-compare`, `--tl-chart-grid`), each with a dark
value: one blue for the figure being read, a grey for what it is compared with. No more pale orange
bars (orange looked like something to press). Bars have rounded tops on the baseline, a wider
invisible hover target shows the exact value, and each chart has "Show as a table".

### Dark mode

- Chosen in the **user menu**: Automatic (the computer's setting, followed live), Light or Dark.
  Remembered on this computer (`localStorage`, key `tastylife.theme`).
- A small script in `<head>` (`src/lib/theme.ts`) sets `<html data-theme>` before the page is drawn, so
  a dark page never flashes white. Caddy's policy already allows inline scripts for the portals.
- One block of dark values in `globals.css`. Pages still use a few of Tailwind's own shades directly
  (red-50 behind an error, emerald-800 for "saved"); those shades get dark values in the same block, so
  no page needed its own dark classes. Strong button colours (red-700 with white text) are unchanged.
  Map pictures are darkened in dark mode.
- **Contrast** (WCAG AA asks 4.5:1 for text), dark: text on cards 15.8:1; less important grey text
  7.1:1 (6.4:1 on a grey panel); half-strength text 4.9:1; coloured badge and notice text 8.8:1 or more
  on its tinted background; near-black on the orange button 9.3:1; chart bars 5.0:1 (blue) and 3.5:1
  (grey). Light: the grey chart colour was darkened to reach 3.1:1, and new text uses at least 60%
  strength (4.7:1).

### Screens that were missing

- **Restaurant offers** (`/offers`, menu: Restaurants): the offers restaurants make in their portal,
  waiting ones first, with the text exactly as customers read it, approve, and reject with a reason the
  restaurant sees. The switch "Approve new offers before they go live" is on the same page. API:
  `OfferReviewController` (already there).
- **Reported reviews** (`/reviews`): reviews a restaurant reported, oldest report first, with the
  reason and note. "Hide review" (with a reason code) or "Keep it published". **API fix:** keeping a
  review used to leave it in the reported queue forever (the queue only looked at "reported and still
  published"). It now also leaves out reviews moderated after the report (`OrderRating::
  scopeReportedAndUnhandled`); the report itself stays on record. The overview counts the same way.
- **Accepting orders by itself** on the restaurant page (Branches tab): per branch, whether it is on
  now, who decided (the restaurant or TastyLife), the restaurant's own choice, and TastyLife's decision
  (let the restaurant choose / always on / always off) with a note the restaurant sees.
- **Delivery zones in marketing segments**: the segment builder lists each city's delivery zones
  (switched-off ones marked) for the "has a saved address in these zones" rule the API already had.
- **Live operations map**: a real street map (Leaflet with OpenStreetMap pictures, as on the zones page;
  `ADMIN_MAP_TILE_URL` can point elsewhere) instead of dots on a blank square. Restaurants, drop-off
  areas (still rounded to about 100 m), drivers (free, busy, position too old), late orders in red and
  orders waiting for a driver dashed. Clicking an order selects it for "give to a driver". The map frames
  everything when it opens or the city changes, then stays where the person put it during live
  refreshes.

### Screenshots

Demo data (`DemoSeeder`) on a scratch database, 1440 px wide, in
[`portal-design/admin/`](portal-design/admin/). The sandbox these were taken in could not reach
OpenStreetMap, so the live map shows its markers on a grey background; on a real server the streets
appear behind them.

| | Before | After |
|---|---|---|
| Overview | ![](portal-design/admin/admin-home-before.png) | ![](portal-design/admin/admin-home-after.png) |
| Orders | ![](portal-design/admin/admin-orders-before.png) | ![](portal-design/admin/admin-orders-after.png) |
| Deliveries | ![](portal-design/admin/admin-deliveries-before.png) | ![](portal-design/admin/admin-deliveries-after.png) |
| Live map | ![](portal-design/admin/admin-live-map-before.png) | ![](portal-design/admin/admin-live-map-after.png) |
| Restaurants | ![](portal-design/admin/admin-restaurants-before.png) | ![](portal-design/admin/admin-restaurants-after.png) |
| Drivers | ![](portal-design/admin/admin-drivers-before.png) | ![](portal-design/admin/admin-drivers-after.png) |
| A restaurant | ![](portal-design/admin/admin-restaurant-detail-before.png) | ![](portal-design/admin/admin-restaurant-detail-after.png) |

Dark mode: [overview](portal-design/admin/admin-home-dark-after.png),
[live map](portal-design/admin/admin-live-map-dark-after.png),
[restaurant offers](portal-design/admin/admin-offers-dark-after.png),
[reported reviews](portal-design/admin/admin-reviews-dark-after.png),
[a restaurant](portal-design/admin/admin-restaurant-detail-dark-after.png).
