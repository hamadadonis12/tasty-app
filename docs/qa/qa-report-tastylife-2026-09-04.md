# TastyLife full-product QA and mobile UX review

Date: 2026-09-04  
Scope: customer app, driver app, restaurant/Kitchen OS, admin, Laravel API skeleton, shared design tokens  
Mode: report-only; product source was not changed

## Executive verdict

**Not release-ready.** The customer app can complete a convincing local demo order and the driver app can complete a separate simulated delivery, but the system is not connected end to end. The order placed in the customer app (`TL-7674`, Maison Kinshasa, **$17.00**, Cash on Delivery) did not appear in the restaurant, driver, or admin surfaces. The customer API call is simulated, the Laravel app has no API routes, the production restaurant app is an empty Phase 0 board, and the production admin is still the default Next.js starter page.

The visual direction is strong—especially the dark/orange customer home and live-tracking concepts—but mobile layout reliability is currently poor. Of 51 catalog screens rendered at three sizes, 37 failed at 320×568, 31 failed at 390×844, and 15 still failed at 1280×720.

## What was tested

- Rendered every catalog screen at **320×568**, **390×844**, and **1280×720**: 51 screens × 3 sizes = **153 render checks**.
- Completed customer onboarding, language selection, permissions skip, phone/OTP entry, address entry, home browsing, search, restaurant selection, item customization, cart, checkout, schedule sheet, tip/payment/contactless options, and order placement.
- Placed local customer order **TL-7674** for a medium-spice Poulet Moambe with fried plantains from Maison Kinshasa. Total: **$17.00** via Cash on Delivery; displayed ETA: **31 minutes**.
- Checked customer order history tabs, notifications, profile, language preference, and theme switching.
- Completed the separate driver flow: onboarding/KYC, go online, receive offer, accept, restaurant pickup, travel to customer, reject an invalid PIN, accept the displayed PIN, complete delivery, and update earnings from **18,500 FC / 6 deliveries** to **21,000 FC / 7 deliveries**.
- Opened the production restaurant app on desktop and mobile.
- Opened the production Next.js admin on desktop/mobile and inspected the richer Flutter admin gallery.
- Ran Flutter analysis/tests for customer, driver, restaurant, and design tokens; ran admin lint and production build checks; inspected the Laravel app routes and tests.

## Release blockers

### P0 — The “end-to-end” order is only a local simulation

The customer order is created in process memory, then `saveOrderToDatabase` waits 400 ms and returns success without making an HTTP request. The Laravel project exposes only its default web welcome route; there is no orders API. The separately running driver app uses its own hard-coded order (`#TL-8842`), the restaurant board remains at zero orders, and the admin has no product UI.

Impact: orders, authentication, payments, restaurant acceptance, dispatch, tracking, history, refunds, and notifications cannot be trusted or reconciled across participants.

Required before release:

1. Define and implement the order/auth/payment API contracts and database state machine.
2. Make order creation idempotent and show a recoverable pending/error state instead of unconditional success.
3. Connect restaurant acceptance, driver assignment, customer tracking, and admin observability to the same order ID/event stream.
4. Add a true cross-app integration test proving one order travels customer → restaurant → driver → delivered → history/admin.

### P0 — Authentication, payment, and delivery verification are not secure

- “Send Code” does not send anything; **any six digits** automatically sign the user in.
- Orange Money, Airtel Money, card, and cash are selectable labels only; checkout performs no authorization or payment confirmation.
- The driver app visibly tells the driver the customer PIN (`4821`). After an invalid attempt, the error says **“try 4821”**, fully defeating handoff verification.
- KYC is hard-coded as approved.

Required before release: real OTP lifecycle and rate limits, server-side sessions, payment provider flows/webhooks, server-generated one-time handoff tokens, attempt limits, audit logging, and KYC status from the backend. Never reveal the expected PIN to the driver.

**Status 2026-09-11 — PARTIALLY ADDRESSED** (commit `3deac84`). The driver UI
no longer prints the customer's code: the pre-attempt hint and the "essayez
4821" error were replaced with copy telling the driver to ask the customer, and
the constant is isolated behind `_demoHandoverCode`. **This does not make
handoff verification secure** — the code is still compared on-device against a
constant, so anyone who reads the binary can complete a delivery. Server-side
generation and validation remain required. OTP, payments and KYC are untouched
and remain release blockers.

### P0 — Order confirmation traps mobile customers

After successful checkout, the order confirmation screen overflows by **338 px** at 320×568, is not scrollable, and leaves both **Track Order** and **Back to Home** unreachable. It also overflows at 390×844 and at the desktop test height. The screen uses a fixed `Column` with two `Spacer`s around a large, content-heavy layout.

Evidence: `screenshots/order-success-mobile-overflow.png`

Required before release: make content scrollable, keep one primary CTA in a safe-area-aware sticky footer, allow the summary to collapse, and test short screens plus large text.

**Status 2026-09-11 — FIXED** (commit `3deac84`). The body is now a single
scroll owner that centres when there is room and scrolls when there is not,
with both CTAs in a sticky safe-area footer. A second overflow in the on-time
guarantee pill (321px, long copy in an unflexed `Row`) was fixed at the same
time. All 6 harness combinations for `order_success_celebration` now pass,
including at 1.3x text scale.

### P0 — Production admin is not an admin product

The Next.js app builds and lints, but `/` is the untouched “To get started, edit the page.tsx file” starter page. Separately, seven Flutter admin gallery designs exist, but **all seven throw layout exceptions at all three tested sizes**; the command center’s content area renders blank because of infinite-width constraints and multiple overflows.

Evidence: `screenshots/admin-placeholder-mobile.png`, `screenshots/admin-flutter-command-center-blank.png`

Required before release: select one production admin implementation, add authentication/role enforcement, wire live data, and implement the operational actions instead of shipping a disconnected gallery.

## High-priority functional and UX findings

### P1 — Address entry is ignored and addresses disagree

I entered **“Gombe, Kinshasa”** and tapped Confirm. The field has no controller/change handler, so the value is discarded. Home then displays **“12 Avenue du Commerce, Gombe, Kinshasa”**, checkout displays **“Avenue de la Justice, 45, Gombe, Kinshasa”**, and an order-history snapshot uses yet another address.

Enhancement: use one address model and one source of truth, require a resolved map pin/landmark plus delivery notes, persist it, and show exactly the same address in checkout, restaurant ticket, driver navigation, receipt, and order history.

### P1 — Production restaurant app is a Phase 0 placeholder

Desktop shows three empty columns—New Orders, Preparing, Ready—with no interactions and zero orders. On 320×568 it is unusable: columns collapse to roughly one word wide and overflow indicators cover the UI. Five richer restaurant gallery screens exist, but every one throws layout exceptions at every tested size, including desktop.

Evidence: `screenshots/restaurant-desktop-empty.png`, `screenshots/restaurant-mobile-overflow.png`

Enhancement: ship a responsive tablet/desktop Kitchen OS with real order cards, accept/reject, prep timers, item availability, delay escalation, ready-for-pickup, sound/visual alerts, offline recovery, and clear empty/error/loading states. If phones are intentionally unsupported, show an explicit supported-device message instead of a broken layout.

### P0 — One shared button style caused 27 of the failed render combinations

*Added 2026-09-11 after re-running the harness with per-exception logging.*

All three button themes in `packages/design-tokens/lib/theme.dart` were
declared with `minimumSize: const Size.fromHeight(52)`. `Size.fromHeight` sets
the **width to `double.infinity`**, so every button in the product carried a
minimum width of infinity. Inside a width-bounded parent that harmlessly means
"stretch to the container", which was the intent. But a `Row` hands its
non-flexible children *unbounded* width, so any button placed directly in a Row
threw `BoxConstraints forces an infinite width` and its entire subtree failed to
lay out.

That single declaration accounts for **all 27 infinite-width render failures**:
9 screens x 3 viewports. The screens are `command_center_overview`,
`dispatch_fleet_command`, `financial_intelligence_risk`,
`logistics_command_financials`, `logistics_command_fleet_overview`,
`logistics_command_live_orders`, `kitchen_os_order_queue`,
`menu_inventory_manager` and `staff_productivity_center` — and it is the reason
the admin command centre rendered as a blank panel rather than merely a
misaligned one. The specific trigger in each case is a header action button
(`Export`, `All Filters`, `Emergency Sync`, `Receive Stock`, …) spread into the
title `Row` of `AdminShell` / `_KitchenShell`.

Note the counts above are per-viewport at the default text scale. Re-running the
harness at 1.0x and 1.3x text scale gives 306 combinations and a baseline of
**171 failures / 135 passes**, of which 54 carry infinite-width exceptions.

Fix: remove the infinite width from the global theme, keep the 52px height, and
make only the intended page CTAs full-width explicitly at their call sites. Row
actions must receive finite or flexible width.

### P1 — Responsive layout is systemically fragile

The full matrix below shows failures in fixed-width rows, long labels, non-scrollable columns, headers, dialogs, summary cards, and shells. Some screens pass at 320 but fail at 390, which indicates breakpoint-specific regressions rather than a simple minimum-width limitation.

Highest-impact examples:

- Schedule Order breaks at all sizes; the desktop checkout sheet overflowed by about **270 px**, with day labels wrapping into fragments such as `TODA/Y`.
- Live Tracking clips the handoff-code area on 320 and reports multiple layout exceptions.
- Customer Restaurant Detail, Customize Order, Checkout, Loyalty, Schedule, Coupon Wallet, and Project Overview fail at both phone sizes.
- Driver KYC overflows by **25 px** on 320; its approval card and dashboard CTA collide.
- All restaurant and Flutter admin gallery screens fail at 1280×720 too.

Evidence: `screenshots/live-tracking-mobile-overflow.png`, `screenshots/driver-kyc-mobile-overflow.png`, `screenshots/restaurant-mobile-overflow.png`

Enhancement: establish responsive primitives (`LayoutBuilder`, `Wrap`, flexible cards, bounded buttons, scrollable content, sticky safe-area CTAs) and add golden/layout tests for at least 320×568, 360×800, 390×844, tablet landscape, and desktop. Test with 200% text scaling and French strings before considering a screen complete.

### P1 — Checkout emits framework errors

The payment list repeatedly reports that a `ListTile` background/ink may be invisible because it is wrapped in `DecoratedBox` instead of `Material`. The exception appears on initial checkout and repeats during tip/payment interactions.

Enhancement: give each interactive payment tile a proper `Material` ancestor, then add interaction tests for selection, focus, hover, keyboard use, and accessibility state.

### P1 — Language selection is cosmetic and inconsistent

- Onboarding defaults to Français but does not save the chosen language.
- The app continued in English after French remained selected.
- Selecting Lingála later changed only the preference label/toast; screen copy stayed English.
- Onboarding offers Kikongo, but Settings contains only French, English, and Lingála.
- English and French are mixed in driver copy (`Dossier Approved !`) and across brands.

Enhancement: move all copy to localization resources, apply locale at the app root, keep the same supported-language list everywhere, and test long translations. Remember the user’s choice across launches.

### P1 — At least 45 visible product actions are inert

Static inspection found **49 empty callbacks** outside the design-system demo (re-counted 2026-09-11; the original estimate was "at least 45"). The heaviest files are `logistics_live_orders_screen.dart` (6), `driver_command_center_screen.dart` (5), `tactical_navigation_screen.dart` (4), `driver_dashboard_screen.dart` (4) and `financial_intelligence_screen.dart` (4). Examples include call/chat/navigation actions, offer actions, favorites/editorial bookmarks, restaurant emergency sync/export/receive stock, and many admin filters/exports/pagination/actions.

Enhancement: hide or disable unavailable actions with honest status copy, or wire them completely. A control that looks active but does nothing is worse than a clearly marked future feature.

## Medium-priority findings

### P2 — Network-dependent imagery/fonts degrade the core experience

The customer home initially showed a blank hero while external imagery loaded. The browser produced a large stream of `Noto Color Emoji` font download warnings. Many core visuals use remote Unsplash images, so slow or unreliable connectivity causes blank content.

Enhancement: bundle brand-critical fonts/icons/assets, provide skeletons and stable aspect-ratio placeholders, cache restaurant media, serve optimized images from an owned CDN, and always show meaningful fallbacks.

### P2 — Branding and money presentation are inconsistent

The product alternates among **TastyLife**, **KINSHASA EATS**, and **LogisAFRICA**. Customer prices/checkout use USD, while wallet and driver earnings use FC, with a fixed 2,700 CDF/USD conversion in code.

Enhancement: define the brand architecture and use it consistently. Pick the primary transaction currency for the market, label conversions clearly, use server-supplied rates when conversion is needed, and keep receipts/payment captures in the authoritative charged currency.

### P2 — Tracking visuals are promising but the data is not trustworthy

The desktop live-tracking screen is one of the strongest designs. On mobile it clips the handoff code. The gallery demo also shows `0 items · Paid` and $17.50 independent of the order actually placed. The route is decorative rather than a real map.

Evidence: `screenshots/live-tracking-desktop.png`, `screenshots/live-tracking-mobile-overflow.png`

Enhancement: use one real order model, fit the PIN without clipping, prioritize ETA/status/next action, show reconnect/late states, and make call/chat usable with privacy-safe relay numbers.

### P2 — Quality gates are not green

- Customer: all **9 tests passed**, but analysis reported **85 issues** (mostly style, plus unused code, deprecated form controls, and icon construction warnings).
- Driver: **1 test passed**; analysis reported **5 deprecation issues**.
- Restaurant: analysis clean; **1 test passed**.
- Shared design tokens: analysis clean, but the theme test fails because Google Fonts is accessed before Flutter test binding initialization.
- Admin: lint and production build passed; build warns about multiple lockfiles/root inference. There are no meaningful product tests.
- API: PHP is unavailable in this environment, so Laravel tests could not run. The repository contains only the framework example tests and no API route to exercise.

Enhancement: make analysis/test/build a required CI gate, fix the design-token test environment, add behavior tests (not only boot tests), and include cross-app contract tests.

## Responsive screen matrix

Legend: ✅ rendered without captured Flutter exceptions; ❌ emitted one or more layout/framework exceptions. These are smoke renders, not proof that every button works.

### Customer (32 screens)

| Screen | 320×568 | 390×844 | 1280×720 |
|---|:---:|:---:|:---:|
| Splash 1 | ✅ | ✅ | ✅ |
| Splash 2 | ❌ | ✅ | ✅ |
| Permissions Onboarding | ✅ | ✅ | ✅ |
| Select Language | ❌ | ❌ | ✅ |
| Login + OTP | ❌ | ✅ | ✅ |
| Delivery Address Setup | ✅ | ✅ | ✅ |
| Immersive Home | ❌ | ❌ | ✅ |
| Immersive Home — Dark | ❌ | ❌ | ✅ |
| Explore Categories | ✅ | ✅ | ✅ |
| Explore TastyLife | ❌ | ❌ | ✅ |
| Smart Search | ✅ | ❌ | ✅ |
| My Favorites | ✅ | ✅ | ✅ |
| Restaurant Detail | ❌ | ❌ | ✅ |
| Customize Your Order | ❌ | ❌ | ✅ |
| Checkout & Payment | ❌ | ❌ | ❌ |
| Order Success | ❌ | ❌ | ❌ |
| Live Order Tracking | ❌ | ❌ | ✅ |
| Order Pickup Verification | ❌ | ✅ | ✅ |
| Proof of Delivery | ✅ | ✅ | ✅ |
| Rate Your Experience | ✅ | ❌ | ✅ |
| Order History + Reorder | ❌ | ✅ | ✅ |
| Loyalty & Rewards Hub | ❌ | ❌ | ✅ |
| Wallet & Payments | ✅ | ✅ | ✅ |
| Notifications | ✅ | ✅ | ✅ |
| Help & Support | ✅ | ✅ | ✅ |
| Account Profile | ❌ | ✅ | ✅ |
| Kinshasa Luxe Delivery | ✅ | ❌ | ✅ |
| Chat with Driver | ✅ | ✅ | ✅ |
| Schedule Order | ❌ | ❌ | ❌ |
| Coupon Wallet | ❌ | ❌ | ✅ |
| Design System UI Kit | ❌ | ✅ | ✅ |
| Project Overview Showcase | ❌ | ❌ | ✅ |

Customer totals: **19/32 failed at 320**, **16/32 at 390**, **3/32 at desktop**.

### Driver gallery (7 screens)

| Screen | 320×568 | 390×844 | 1280×720 |
|---|:---:|:---:|:---:|
| Driver Dashboard | ❌ | ❌ | ✅ |
| Driver Command Center | ❌ | ✅ | ✅ |
| Incoming Order Offer | ❌ | ✅ | ✅ |
| New Order Offer | ❌ | ❌ | ✅ |
| Tactical Navigation | ✅ | ✅ | ✅ |
| Earnings & Performance | ❌ | ❌ | ✅ |
| Shift & Streak Manager | ❌ | ✅ | ✅ |

Driver-gallery totals: **6/7 failed at 320**, **3/7 at 390**, **0/7 at desktop**. The separate production driver app additionally fails on its 320px KYC screen.

### Restaurant gallery (5 screens)

| Screen | 320×568 | 390×844 | 1280×720 |
|---|:---:|:---:|:---:|
| Kitchen OS Live Orders | ❌ | ❌ | ❌ |
| Kitchen OS Order Queue | ❌ | ❌ | ❌ |
| Inventory & Menu Manager | ❌ | ❌ | ❌ |
| Menu Inventory Manager | ❌ | ❌ | ❌ |
| Staff Productivity Center | ❌ | ❌ | ❌ |

Restaurant-gallery totals: **5/5 failed at every size**.

### Flutter admin gallery (7 screens)

| Screen | 320×568 | 390×844 | 1280×720 |
|---|:---:|:---:|:---:|
| Command Center Overview | ❌ | ❌ | ❌ |
| Logistics Command | ❌ | ❌ | ❌ |
| Logistics — Live Orders | ❌ | ❌ | ❌ |
| Logistics — Fleet Overview | ❌ | ❌ | ❌ |
| Logistics — Financials | ❌ | ❌ | ❌ |
| Dispatch Fleet Command | ❌ | ❌ | ❌ |
| Financial Intelligence & Risk | ❌ | ❌ | ❌ |

Flutter-admin totals: **7/7 failed at every size**. The separate production Next.js admin is a starter page rather than these screens.

## Mobile UX/UI assessment

### What already works well

- The dark/orange visual language is memorable and appropriate for food/delivery.
- Customer home, restaurant cards, customization, cart math, and the desktop tracking concept form a coherent demo journey.
- Sticky checkout confirmation and immediate total updates are good interaction patterns when the surrounding layout is stable.
- The driver offer clearly communicates payout, restaurant, customer, and countdown.
- Theme switching and notification read-state changes work locally.

### Recommended mobile design rules

1. **One scroll owner per screen.** Avoid fixed vertical `Column` stacks for content-heavy pages; keep only the primary CTA sticky.
2. **Let text dictate height.** Do not lock cards or rows to heights that assume English. Use wrapping, flexible columns, and bounded trailing controls.
3. **Design from 320 upward.** Make 320×568 the structural baseline, then enhance for larger phones/tablets.
4. **Use predictable breakpoints.** The 320-pass/390-fail regressions show conditional layouts need simplification and dedicated tests.
5. **Protect the bottom edge.** Bottom navigation and sticky CTAs must include safe-area and keyboard insets and must not cover final list content.
6. **Prioritize delivery essentials.** On live tracking, surface status, ETA, address, support, and PIN; move secondary visual/detail content below.
7. **Bundle critical visuals.** Core navigation, status, brand, and fallback graphics must work on a slow connection.
8. **Accessibility by construction.** Minimum 44–48 px targets, visible focus, semantic labels for custom controls, contrast checks, reduced-motion support, and tests at large text sizes.

## Suggested implementation order

### Phase 1 — Release safety

- Real backend order state, auth, payment, and event synchronization.
- Fix mobile order success, checkout framework errors, address persistence, and driver PIN exposure.
- Decide which admin/restaurant/driver implementations are production and remove the split between gallery and shipped apps.

### Phase 2 — Responsive foundation

- Build shared responsive shells and primitives.
- Fix all ❌ entries in the matrix, starting with checkout/success/tracking/schedule and the operational restaurant/admin views.
- Add device-size, large-text, keyboard, offline, and slow-network test coverage.

### Phase 3 — Product completeness

- Wire or honestly disable the 45 inert actions.
- Implement cancellations, out-of-stock substitutions, retries, refunds, driver reassignment, delayed-order escalation, and support escalation.
- Complete localization, branding, currency, and persistence.

### Phase 4 — Polish and measurement

- Optimize imagery/fonts and startup/loading states.
- Add analytics for onboarding drop-off, search-to-cart, checkout errors, order-state latency, cancellation reasons, and delivery exceptions.
- Run usability testing in the target market on low-end Android devices and constrained networks.

## QA artifacts

- Responsive smoke harness: `all_screens_smoke_test.dart`
- Screenshot evidence: `screenshots/`

The harness and screenshots are QA-only artifacts under `.gstack/qa-reports/`; no application source was modified during this review.

---

## Addendum — frontend stabilisation pass (2026-09-11)

Backend, authentication, payment integration, portals and dispatch were
explicitly **out of scope** for this pass and remain planned phases. Every P0
in this report that depends on them is still open.

### Harness re-baselined

The original harness collapsed each screen's errors into Flutter's
"Multiple exceptions (N)" summary, which hid the shared causes. It was
re-instrumented to log every exception individually with the source location of
the offending widget (`apps/customer/test/harness/`), and extended to cover
**1.0x and 1.3x text scale** — 51 screens x 3 viewports x 2 scales = 306
combinations.

Re-running the original configuration reproduced this report's matrix exactly
(37 / 31 / 15), confirming the numbers. Text scaling added 5 further failures
that the original sweep could not see.

### Results

| Measure | Baseline | After pass | |
|---|---:|---:|---|
| Total failing combinations | 171 | **147** | -24 |
| Infinite-width constraint exceptions | 54 | **0** | eliminated |
| Customer surface failures | 79 | **67** | -12 |
| 1280x720 @ 1.0x | 15 | **8** | -7 |
| 390x844 @ 1.0x | 31 | **28** | -3 |
| 320x568 @ 1.0x | 37 | **34** | -3 |

Individual screens taken from complete failure to complete pass:
`order_success_celebration` (6/6) and `schedule_order` (6/6).

### What was fixed, by shared cause

1. **Button theme** (commit `9437a01`) — `Size.fromHeight` gave every button an
   infinite minimum width. Removed from the global theme, 52px height kept,
   full width now opt-in via `TastyButtonStyles.fullWidth`. Eliminated all 54
   infinite-width exceptions and un-blanked 9 admin/kitchen screens.
2. **Order Success** (commit `3deac84`) — one scroll owner plus a sticky
   safe-area footer; customers can no longer be stranded after checkout.
3. **Operational shells** (commit `1a438a1`) — nav labels ellipsize, headers
   wrap, and below 900px the fixed rail becomes a drawer. These two files alone
   were 236 of 401 attributed errors.
4. **Schedule Order** (commit `1a438a1`) — bounded scrollable sheet, and
   heights derived from the text scaler rather than hard-coded.

New guard: `apps/customer/test/cta_full_width_test.dart` asserts the intended
page CTAs still span the page, so the button change cannot silently shrink them.

### Still open

147 combinations still fail, almost entirely ordinary `RenderFlex` overflows
now that the fatal constraint errors are gone. They are spread thinly across
individual screens rather than concentrated in shared code — the remaining top
offenders are ~14 errors each in `inventory_manager_screen`,
`menu_manager_screen` and the admin dashboards.

The largest remaining question is a **product decision, not a bug**: the admin
and Kitchen OS screens are desktop/tablet operational tools, and much of their
320px failure count comes from trying to render a dense dashboard on a phone.
This report's own recommendation was to "show an explicit supported-device
message instead of a broken layout". That has **not** been implemented, because
it changes product behaviour rather than fixing a defect. Deciding the minimum
supported width for the admin and restaurant surfaces would resolve a large
share of the remaining failures at a stroke.
