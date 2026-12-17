# Portal design 2027 — admin console, restaurant portal, fleet portal

**Status:** built on branch `feature/portals-2027` (December 2026), from the design the owner approved
("TastyLife portals 2027"). This changes how the three portals look. No API change, and no page changes
what it does.

## What changed in all three

- **Light by default, dark when chosen.** Each portal has Light, Dark and Automatic (same as this
  computer). Nothing chosen means light. The choice is kept on this computer (`tastylife.theme` in local
  storage) and is applied to `<html data-theme>` by a small script in `<head>`, before the page is
  drawn, so a dark page never flashes white. Admin: in the person menu. Restaurant portal: in the
  account menu. Fleet portal: at the bottom of the left menu.
- **One typeface: Geist**, served with the portal itself (`@fontsource-variable/geist`), no outside font
  host. Figures use tabular numbers so columns line up.
- **The real logo** (`public/brand/logo.png`, and `logo-light.png` for dark backgrounds) instead of a
  letter in a square.
- **Corners:** 20 px for cards, 14 px for panels inside them, 11 px for buttons and fields. Cards have a
  1 px border and no shadow.
- **Colours** are still written once, as `--tl-*` variables at the top of each `globals.css`; pages
  never name a colour. Saffron (`#FF9930`) is for the one thing to press and for "you are here". Green,
  amber, red and blue mean good, careful, wrong and information, and nothing else.

| | Light page | Light text | Dark page | Dark surface |
|---|---|---|---|---|
| Admin console | `#F2F3F5` | `#0E0F11` | `#0B0C0E` | `#141619` |
| Restaurant portal | `#F7F4F0` (warm) | `#1F1A14` | `#0B0C0E` | `#141619` |
| Fleet portal | `#F2F3F5` | `#0E0F11` | `#0B0C0E` | `#141619` |

## Admin console

- The menu on the left is near-black in both modes. Its six sections (Operations, People, Restaurants,
  Money, Growth, Platform) fold. The section holding the open page starts open; the others are closed
  until clicked. The active page is a saffron row. The menu still narrows to icons.
- Overview opens with a near-black **Right now** panel: orders in progress, drivers online, average
  delivery time and late orders, each opening the page behind it. The day's figures follow as cards.
- Sign in, forgotten password and set password share a frame: the form on the left, a near-black panel
  on the right on wide screens.
- Labels are tinted blocks with strong text; tables have a white head and taller rows.

## Restaurant portal

- **One bar across the top** replaces the side rail: logo, branch, the store status, then the pages as
  tabs (Today, Orders, Menu, Offers, Reviews, Payments, Reports, Store, Staff), then sound,
  notifications and the account. The store's own pages (hours, listing, till, documents, setup) are
  under one **Store** tab, with their own row of tabs under the bar. Account is in the account menu.
- Phones keep the bottom bar (Today, Orders, Menu, More).
- Dark mode is now a choice in the account menu, light by default. It used to follow the device.

## Fleet portal

- Was dark only. Now light by default, with the dark command-centre look as the dark choice. Every
  hard-coded colour was replaced by a variable with a light and a dark value.
- The map pictures follow the mode: OpenStreetMap in light, the same pictures dimmed in dark (CARTO's
  "positron" and "dark matter" now need a key). A provider set with `FLEET_MAP_TILE_URL` is used as given.
- The picture beside sign-in stays dark in both modes (`.theme-dark`).

## Checking it

- `pnpm lint`, `pnpm typecheck`, `pnpm test` and `pnpm build` pass in `apps/admin`, `apps/owner` and
  `apps/fleet`.
- Screenshots were taken of each portal in light and dark against the local API with the demo data.
