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

**Not added.** Neither portal had dark mode before, and the pages still use white and pale-colour
classes directly in many places. A half-dark portal would look worse than a light one. All colours are
now CSS variables, so dark mode means one more block of values plus a review of each page. That is left
for later.

## The frame round every page (app shell)

`src/components/app-shell.tsx` (the same file in both portals):

- **Left menu grouped by area, with icons.** The icons are drawn in `src/components/icons.tsx`, so
  nothing extra is downloaded.
  - Owner: *Service* (Dashboard, Orders) · *Menu* (Menu, Menu extras, Hours, Listing) · *Business*
    (Reports, Payments) · *Settings* (Staff, Setup, Account).
  - Admin: Overview · *Operations* (Deliveries, Orders, Offers, Failed deliveries, Support) ·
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

- Dark mode (see above).
- Some pages still set their own sizes and colours (for example the owner dashboard's own tiles, and
  page titles at 20 px on some pages and 24 px on others). They follow the new colours already. Moving
  them onto the shared pieces is page-by-page tidying.
- The charts keep their pale orange bars. A chart colour set is a separate piece of work.
