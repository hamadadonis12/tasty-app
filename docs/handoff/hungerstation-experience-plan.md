# TastyLife customer app: working like HungerStation

Written 11 Dec 2026. Code read on `origin/release/tracker-close-out` (commit `d53ef78`), app folder `apps/customer`. No files were edited.

**The owner's rule:** *"Same user experience, not design."* This plan copies how HungerStation **works**: the steps, the states, the feedback, the speed and the number of taps. It does not copy how it **looks**. TastyLife keeps its current look: its orange brand, glass bottom bar, fonts, illustrations and wording style. Nothing here copies HungerStation's name, logo, colours, pictures or text.

This plan sits on top of the earlier audit, `/home/claude/work/ux-customer-findings.md`, which covers busy, closed and paused states, wording and accessibility. It does not repeat that audit.

---

## 0. How to read this

For every flow there are four parts:

1. **HungerStation**: what it does, step by step.
2. **TastyLife now**: the file and what it does today.
3. **Change**: exactly what to build. This covers behaviour, states, the data the screen needs, and whether the API already sends that data. **API ✅** means the field is already there. **API ➕** means the backend must add it.
4. **Priority**: **Launch** (must have before going live) or **Next** (first update after launch).

**Owner tags** show work already taken by a current worker, so nobody builds it twice:
- **[A]**: Worker A. Active-order card, several orders at once, checkout totals and map, restaurant Info tab and chips.
- **[B]**: Worker B. QA bug fixes for support, legal, favourites, the Orders tab, reorder, dark mode and similar.
- **[C]**: Worker C. Search, categories, moods, the location API and build config.

### Where the HungerStation behaviour comes from (sources)

Public, written detail about HungerStation's in-app screens is thin. The App Store listing and reviews confirm the main features. HungerStation belongs to Delivery Hero, which also owns talabat, and talabat's help pages document the same company's rules (cancelling, late orders, refunds). The rest is the standard flow of HungerStation and its sister apps. Steps marked *(check on a phone)* should be confirmed by opening the real app in Saudi Arabia, or with a VPN and a Saudi store account, before building.

- App Store listing (Saudi and UK). Confirms the 4-step flow (set location, choose a store, add to cart, order), step-by-step tracking, smart filters, scheduled orders, cash, card and Apple Pay, daily deals, real reviews, 24/7 support and a free-delivery membership. https://apps.apple.com/sa/app/id596011949 and https://apps.apple.com/gb/app/hungerstation/id596011949
- App Store reviews on the same pages. Main complaints: the total changing between the bag and the charge; a membership pop-up at payment; the arrival time being pushed back again and again; orders cancelled without a call; support chats closed before the problem was solved; no refund for missing items. **These are lessons on what to avoid, not things to copy.**
- talabat FAQ, the same parent company's rules. You can cancel within the first 5 minutes, or once an order is 20+ minutes past its promised time. Missing or wrong items go through support, which raises a complaint with the restaurant. Refunds take a few working days. Compensation credit is time-limited. https://talabat.com/uae/faq/
- Third-party refund guide for the Delivery Hero apps: Orders → pick the order → Get help → choose an issue (missing, wrong, cold, late) → submit. https://www.joinchargeback.com/refunds/how-to-get-a-talabat-refund
- HungerStation subscription summary (third party): free or cheaper delivery, member deals, priority support. https://subger.com/en/service/hungerstation-extra-sa
- Feature round-up (third party): live tracking with "driver at restaurant" → "on the way" with an arrival time, filters, scheduled orders, reorder from past orders. https://miracuves.com/blog/hungerstation-app-features.md
- HungerStation FAQ (questions only): https://hungerstation.com/sa-en/faqs

---

## 1. The ideas behind HungerStation's experience

These eight ideas run through every flow below.

1. **The address comes first and is always one tap away.** Everything shown (which restaurants, the times, the fees) is for *this* address. Changing it opens a quick sheet, not a new page.
2. **Show the time and the fee before the customer taps.** Every restaurant row shows how long and how much, so there are no surprises later.
3. **A dish without options goes in with one tap.** Only dishes with choices open the options sheet.
4. **The bag is always visible.** A bar at the bottom shows the item count and the total. It grows when an item is added.
5. **Checkout is one screen.** Address, time, payment, tip, code and total are all on one scroll. One button places the order. The total shown on the button is the total charged.
6. **After ordering, the order follows the customer everywhere.** A floating card on every tab, a lock-screen card, and push messages at each step, each giving one sentence and a time window.
7. **Problems are fixed from the order itself.** "Get help" on the order shows the right choices for that stage (late, missing item, wrong item, cancel), with nothing to search for.
8. **Coming back is fast.** "Order again" puts the same items back in the bag, and the last address and payment method are remembered.

---

## 2. Flows

### 2.1 Find food (home, address, search, lists)

**HungerStation, step by step**
1. The app opens on Home. The top bar shows the delivery address ("Home – Al Olaya…"). Tapping it opens a **bottom sheet**: saved addresses, "Use current location", "Add new address". Picking one closes the sheet and Home reloads for that address, with no page change.
2. A search field sits under the address. Tapping it opens search with recent searches and popular searches *(check on a phone)*.
3. A swipeable offers carousel. Each banner opens a filtered list or a restaurant.
4. Large tiles for each service (Restaurants, Grocery, Pharmacy and so on), then a row of cuisine circles.
5. **"Order again"** (also called "your usual"): a horizontal row of past orders. One tap opens the restaurant with the bag already filled *(check on a phone; some versions open the restaurant only)*.
6. Restaurant rows. Each row shows the name, cuisines, rating with a count, a time window (for example "25–35 min"), the delivery fee or "Free delivery", and an offer label ("20% off", "Free delivery"). Closed restaurants drop to the bottom with "Opens at 6:00 PM" and can still be scheduled.
7. Filter and sort chips above the list (Offers, Free delivery, Rating, Fastest). The list changes at once and the number of results shows.
8. While loading, grey placeholder rows hold the layout. Nothing jumps when data arrives.

**TastyLife now**
- `screens/customer/home_shell.dart`: four tabs: Home, Discover (search), Orders, Profile.
- `screens/customer/immersive_home_screen.dart`: in order, location header, hero with search and "Track order", points card, "Find My Craving" card, promo stories (open category lists), "Delivering to you" trending rail, "Order Again" (**one** past order only; Reorder **opens the restaurant but does not fill the bag**, lines 1431–1466), then "All Restaurants" with a list/grid toggle. Pull to refresh works. Filter chips were removed because the API had no offers, fee or rating data (comment at lines 71–73).
- `widgets/tasty_location_header.dart`: tapping the address **pushes a full page**, `delivery_address_setup_screen.dart`.
- `screens/customer/smart_search_screen.dart`: recent searches, "Search by mood", voice search, and results for dishes and restaurants. **[C]** owns this file.
- Restaurant data (`domain/models/catalogue_models.dart` `ServiceableRestaurant`): `etaMinutes`, `ratingAverage`, `ratingCount`, `isOpen`, `nextOpeningAt`, `promoted`, `cuisines`, `tags`, `branchState`. **It has no per-restaurant delivery fee, minimum order, offer label or logo/cover picture.**

**Change**

| # | Behaviour to build | Data | API | Priority | Owner |
|---|---|---|---|---|---|
| F1 | **Address sheet.** Tapping the address in the header opens a bottom sheet instead of a page. It lists saved addresses (the chosen one ticked), then "Use my current location", then "Add a new address" (which opens the existing map page). Picking one closes the sheet, sets the address, and reloads Home and any open menu. Show a short note, "Showing restaurants for Gombe – Home", for 2 seconds. If the bag belongs to a restaurant that does not reach the new address, ask first: "Your bag is from X, which doesn't deliver here. Change address and empty the bag?" | `GET /customer/addresses` | ✅ | Launch | new |
| F2 | **Time window, not one number.** On every restaurant row, show "25–35 min" (eta − 5 to eta + 5, rounded to 5). Never show a bare "30 min". The same window must show on the menu header and at checkout, so the promise does not change from screen to screen. | `eta` | ✅ | Launch | new |
| F3 | **Fee on the row.** Show "Delivery 2 000 FC" or "Free delivery" on every row, so nobody meets the fee for the first time at checkout. | per-restaurant `delivery_fee_centimes` for the current address, plus `free_delivery_over_centimes` | ➕ add to `GET /customer/restaurants` | Launch | new |
| F4 | **Offer label on the row and in the menu header** ("−20% on burgers", "Free delivery over 20 000 FC"). A tap on the label shows the offer's conditions in a small sheet. | `offers[]: {label, kind, conditions}` per restaurant. Admin promotions and discount codes exist, but **no customer endpoint lists them**. | ➕ | Next | new |
| F5 | **Sort and filter chips come back, but only real ones:** "Open now", "Fastest" (sort by eta), "Top rated" (rating ≥ 4 with ≥ 10 ratings), "Free delivery" (after F3), "Offers" (after F4). The list updates in place with no new page, and shows "12 restaurants". If nothing matches, say "No restaurant matches. Clear filters" with a button. **[C] owns `catalogue/filters`.** Agree with C that the chips read from C's filter API. | `GET /customer/catalogue/filters` | ✅ (C) | Launch for Open now / Fastest / Top rated; Next for the rest | C / new |
| F6 | **Closed restaurants go to the bottom** under "Closed now". The row says "Opens at 18:00" and still opens, so the customer can schedule. Already recommended in the UX audit §0. | `is_open`, `next_opening_at`, `branchState` | ✅ | Launch | new (B if already in progress) |
| F7 | **"Order again" row.** Show up to 10 past *delivered* orders, newest first, one per restaurant, side-scrolling. Tapping a card runs the **Reorder flow** (§2.11). It is hidden for guests and for customers with no orders (as today). | the order's lines with item and option ids | ➕ (see §2.11) | Launch | after B (B owns reorder bugs) |
| F8 | **Grey placeholders while loading.** On first load, show 1 hero, 1 rail and 4 placeholder rows. On refresh, keep the old list visible with a thin progress line at the top. Never a blank screen or a lone spinner. | — | — | Launch | new |
| F9 | **One promo carousel** under search: auto-advances every 4 s, stops when touched, and a tap opens a filtered list or a restaurant. Until offers exist (F4), the banners are built from `promoted` restaurants and the points balance. | `promoted` | ✅ | Next | new |
| F10 | **Fewer cards above the list.** Today, header + hero + points card + craving card + stories + rail all come before the first restaurant. HungerStation reaches the first restaurant row within about one screen. New order: address bar → search → carousel → cuisine circles (current stories) → Order again → restaurant list. The points card moves into the carousel. "Find My Craving" moves into search (mood chips are already there, **[C]**). | — | — | Launch | new |

---

### 2.2 Restaurant and menu

**HungerStation, step by step**
1. The header shows the restaurant name, rating (tap → reviews), time window, delivery fee, minimum order and an offers strip.
2. As the customer scrolls, the header shrinks to a **sticky bar** with the restaurant name and a search icon. A **category tab row sticks under it.** The highlighted tab follows the scroll, and tapping a tab scrolls to that section.
3. "Popular" or "Most ordered" sits as the first section.
4. Each dish row shows the name, a short description, the price (old price crossed out when discounted) and a **"+" button**. If the dish has no required options, "+" adds it at once. The "+" then turns into **− 1 +** on the row. If it has options, the options sheet opens.
5. Search inside the menu (the magnifier in the sticky bar) filters the dishes as you type.
6. A **bag bar** appears at the bottom after the first add: "View bag · 2 items · 45 SAR". If a minimum order applies: "Add 10 SAR more to order".
7. Closed or busy: a banner at the top ("Closed, opens at 6 PM. Schedule an order") with dishes still browsable.

**TastyLife now**
- `screens/customer/restaurant_detail_screen.dart`: shrinking hero, a sticky tab bar with **Menu / Reviews / Info**, then in the Menu tab a **sticky category chip bar that follows the scroll** and a "≡" button listing all categories (lines 493–900). The bottom bag pill shows "View bag". Sold-out and "Available from 07:00" dishes are greyed out. Pull to refresh works.
- **Every dish tap opens the full customise page**, even dishes with no options (`_MenuItemTile` onTap, around line 1112). There is no add-from-the-row.
- The Reviews tab says "No reviews yet" (the API has ratings, but not public review text).
- The Info tab shows the address and cuisine. **[A]** is reworking Info and the chips.

**Change**

| # | Behaviour to build | Data | API | Priority | Owner |
|---|---|---|---|---|---|
| R1 | **Add from the row.** "+" on a dish with no options (or only optional ones) adds 1 straight away. A light vibration, a "+1" pop on the bag bar, and the row button turns into **− qty +**. "−" down to 0 removes the line. A dish with required options opens the sheet (R4). Tapping the dish *name/photo* still opens the detail sheet. | `modifier_groups[].required/min_select` | ✅ | Launch | new |
| R2 | **Bag bar with the total and the minimum.** "View bag · 3 items · 24 500 FC". When under the small-order threshold: "Add 3 000 FC more to avoid the small-order fee". Price it locally from menu prices for speed, then correct it from `cart/validate` once the customer stops adding for 600 ms. | small-order threshold | ➕ (only the fee amount exists today, not the threshold) | Launch | new |
| R3 | **Search inside the menu.** A magnifier in the collapsed bar filters dishes by name and description as you type. "No dish called 'x' here" if nothing matches. | menu already loaded | ✅ | Next | new |
| R4 | **Popular first.** A "Popular" section on top with the 6 most-ordered dishes of this branch. | `popular_item_ids[]` on the menu | ➕ | Next | new |
| R5 | **Header facts in one line:** "★ 4.6 (120) · 25–35 min · Delivery 2 000 FC". Rating opens a sheet with the score breakdown (no invented reviews). | rating ✅, fee ➕ (F3) | part | Launch | **[A]** owns Info and chips. Add this after A merges. |
| R6 | **Reviews tab:** replace "No reviews yet" with real ratings: average, count, and the last 20 comments (first name + initial, date). Hide the tab when there are fewer than 5 ratings. | `GET /customer/restaurants/{id}/ratings` (owner and admin have one; customer does not) | ➕ | Next | new |
| R7 | **Closed / busy banner keeps the menu open** and offers "Schedule for later" (slots API exists). Already in the UX audit §0. | `branches/{id}/slots` | ✅ | Launch | new |

---

### 2.3 Item options

**HungerStation, step by step**
1. Opens as a **bottom sheet** over the menu (the menu stays visible behind it). Photo, name, description and price at the top.
2. Option groups each have a "Required" or "Optional" label and a rule ("Choose 1", "Up to 3").
3. **The Add button is active even when choices are missing.** Tapping it scrolls to the first missing group, briefly shakes or highlights it, and shows "Please choose your bread".
4. Price updates live as options change. A quantity stepper sits next to Add. A notes field ("Special instructions") comes last.
5. Add closes the sheet and the bag bar updates.

**TastyLife now**
- `screens/customer/customize_order_screen.dart`: a full page (not a sheet) with a collapsing photo, groups with Required/Optional labels and rule text, a live price and a stepper. **When a required group is missing, the button is disabled and its label changes to "Choose {group}"** (lines 42–64, 430–470). The customer has to find the group themselves. The order API accepts a `notes` field on each line, but this page has **no notes field**. A different-restaurant bag asks before replacing (good).

**Change**

| # | Behaviour to build | Data | API | Priority | Owner |
|---|---|---|---|---|---|
| O1 | **Show as a bottom sheet** (draggable, 92% height, drag down to close). Same contents. | — | — | Launch | new |
| O2 | **Add is always tappable.** If something is missing: scroll to the first missing group, flash it once, and give a short error vibration. The button text stays "Add · 12 500 FC". | `required`, `min_select` | ✅ | Launch | new |
| O3 | **Auto-pick when only one choice is possible** (a required group with a single option). Keep today's pre-pick of the first option for single-choice required groups, but show it as chosen. | ✅ | ✅ | Launch | new |
| O4 | **"Max reached" feedback.** When a multi-choice group is full, the other options grey out and "Up to 3" turns orange-text for 1 s when tapped. | `max_select` | ✅ | Launch | new |
| O5 | **Notes field** "Anything the kitchen should know?" (max 140 characters), sent as line `notes`. | `CartLineRequest.notes` | ✅ | Next | new |
| O6 | **Editing from the bag** opens the same sheet with the current choices filled in. The button reads "Update · 12 500 FC". | — | — | Next | new |

---

### 2.4 Bag

**HungerStation, step by step**
1. Restaurant name at the top. Lines show the quantity, name, chosen options and price, with − / + steppers. Swipe or tap the bin to remove.
2. "Add more items" goes back to the same menu.
3. Sometimes "You may also like" (drinks, desserts) *(check on a phone)*.
4. Bottom: subtotal and a "Checkout" button. A minimum-order shortfall shows as text and the button is blocked.
5. The bag survives closing the app.

**TastyLife now**
- `screens/customer/cart_screen.dart`: a list with steppers and remove, a "Clear" button, an empty state with "Browse restaurants", and a sticky "Checkout · subtotal". There is **no restaurant name header, no "Add more items", and no live server check before checkout** (that happens at checkout). The bag is saved on the phone (`state/basket_store.dart`).

**Change**

| # | Behaviour to build | Data | API | Priority | Owner |
|---|---|---|---|---|---|
| B1 | **Restaurant header + "Add more items"** returning to that restaurant's menu (pop if it came from there, push if not). | branch in cart | ✅ | Launch | new |
| B2 | **Check the bag on open** with `cart/validate`. Show the changes in plain words at the top: "Chicken burger is now 6 500 FC (was 6 000)", "Fries sold out, removed". These come from the API's `changes[]`. Today they are only shown at checkout. | `changes[]` | ✅ | Launch | new |
| B3 | **Undo on remove:** "Fries removed · Undo" for 4 s. | — | — | Launch | new |
| B4 | **Bag older than 24 h:** on open, check it again. If the restaurant is closed, show "X is closed now. Schedule or empty bag". | ✅ | ✅ | Launch | new |
| B5 | "You may also like": 3 drinks or desserts from the same menu (by category name). | menu | ✅ | Next | new |

---

### 2.5 Checkout

**HungerStation, step by step**
1. One page: delivery address with a small map preview and "Change", delivery time (ASAP with a window, or a scheduled slot), payment method (last used is pre-selected), voucher or code field, rider tip chips, and a price summary.
2. A "Place order · total" button. The number on the button equals the charge. *(Reviews complain about totals changing and a membership pop-up at payment. **Do not copy that.**)*
3. If something fails, the error appears right where the problem is (for example under payment), not as a separate page.

**TastyLife now**
- `screens/customer/checkout_payment_screen.dart` already covers nearly all of this: delivery or pick-up switch, address card with map and instructions, ASAP or a slot sheet, payment tiles (cash and mobile money), driver tip chips (No tip / presets / Other), leave at the door, points and discount code (`_SavingsCard`), an itemised summary including the busy, small-order and tax lines, and a sticky "Confirm Order · amount" button. Problems are shown up front (`checkout_issues.dart`). A mobile-money order is created unpaid and then paid from here.
- **[A]** is doing the checkout totals and map work.

**Change** (small, behaviour only; build after A merges)

| # | Behaviour to build | Data | API | Priority | Owner |
|---|---|---|---|---|---|
| C1 | **Remember last choices:** last payment method, last tip choice, and "leave at door" are pre-selected for the next order. | stored on the phone | — | Launch | new |
| C2 | **ASAP shows the same window** as the menu: "ASAP · 25–35 min". | `eta` | ✅ | Launch | **[A]** if it touches the totals or time card. Otherwise new. |
| C3 | **The button total equals the summary total**, always from the last `cart/validate`. If the quote expires (`quote_expires_at`), price it again quietly. If the total changes, show "The total changed to X" and need one more tap. | `quote_id`, `quote_expires_at` | ✅ | Launch | **[A]** |
| C4 | **Code field collapsed by default** ("Have a code?"), opening in place. Points use a single switch. | ✅ | ✅ | Launch | new |
| C5 | **Never add anything at payment** (no upsell or membership pop-up between Confirm and payment). Write this down as a rule. | — | — | Launch | rule |

---

### 2.6 Payment (mobile money and cash)

**HungerStation:** card or Apple Pay sheet, then straight back to the order. Cash needs no step.

**TastyLife now:** cash places the order at once. Mobile money: the order is held unpaid, the customer types a number, approves on the phone, and there is a time limit with "Cancel order" (`features/checkout/pay_step.dart`, `order_payment.dart`). This is already good, and fits Congo better than cards.

**Change**

| # | Behaviour | Priority |
|---|---|---|
| P1 | **Pre-fill the phone number** with the account number. Remember the last mobile-money operator. | Launch |
| P2 | **Waiting screen in plain steps:** "1. Check your phone. 2. Enter your PIN. 3. We'll continue on our own." Show a countdown to `payment_due_at`. After 60 s without an answer: "Didn't get the prompt? Send again". | Launch |
| P3 | **When the app is reopened during payment**, return to the waiting screen, not Home. | Launch |

API ✅ for all three (`payment_due_at`, `payments/{id}` polling).

---

### 2.7 Right after ordering

**HungerStation, step by step**
1. A short "Order placed" confirmation, then straight into tracking. It also asks for notification permission if not given *(check on a phone)*.
2. Back on Home, a **floating order card** sits above the tab bar on every tab: restaurant logo, a status sentence ("Your order is being prepared"), an arrival window ("Arriving 8:10–8:20 PM"), an **on-time** label, and a **progress bar in segments** (sent, preparing, on the way, delivered). With two orders, the cards stack and can be swiped.
3. A lock-screen card (iOS Live Activity, Android ongoing notification) mirrors the same status, window and progress.

**TastyLife now**
- `home_shell.dart` `_ActiveOrderBar`: a slim one-line bar with the status sentence, reference and chevron. It refreshes every 60 s and when the app comes back.
- `services/live_order_card.dart`, `live_activity.dart`, iOS `OrderWidgets/OrderLiveActivity.swift`, Android `OrderWidget.kt` + `live_order_notification.dart`: the lock-screen card **already has** the headline, ETA window, driver, progress and on-time fields.
- `live_tracking_screen.dart` shows "Order {ref} is on its way too" for a second active order.
- **[A]** owns the active order card and multiple orders (and is adding `ActiveOrderLimit` and `OrderArrival` in the API).

**Change**: A builds this. The list below is what A's card should do, as a checklist to review A's work against:
- [ ] The card shows: logo (or first letter), one status sentence, "Arriving 19:10–19:20", an on-time / "running late" label, and 4 progress segments.
- [ ] Tapping opens tracking for *that* order. Two or more orders appear as a swipeable stack with "1 of 2".
- [ ] The card updates from the live socket, not only from the 60 s timer (`services/live_socket.dart` exists).
- [ ] When an order is delivered, the card shows "Delivered ✓ · Rate your order" for 10 minutes, then goes away.
- [ ] The lock-screen card, the in-app card and tracking use the **same** sentence and window (one source: `LiveOrderCardContent`).
- [ ] Ask for notification permission **once, right after the first order**, with a reason: "Get told when your food is on the way".

**Priority:** Launch. **Owner:** **[A]**.

---

### 2.8 Tracking

**HungerStation, step by step**
1. A map takes the top half (restaurant pin, home pin, and the rider moving once picked up). The bottom half is a sheet you can drag up.
2. The sheet shows a big status sentence, the arrival window and the on-time label, then a **timeline**: Order received → Preparing → Rider on the way → Delivered, each with the time it happened.
3. A rider card (first name, vehicle, call or chat button) appears once a rider is assigned.
4. Order details (items, total) are collapsed at the bottom.
5. **"Help" in the top bar** opens order-specific help (§2.10).
6. When the order is delivered, the screen switches to a "Delivered" state with **rate** and **tip** right there.

**TastyLife now**
- `features/tracking/live_tracking_screen.dart`: a scrolling list. A "placed" note, a status card ("Order {ref} · {status}", "Arriving around 19:15", "Updated 19:02 · reconnecting"), pay-now, cancelled card, "also on its way", **a map card in the middle of the list**, a driver card with a call button, the handover code card, cancel (only when `placed`), and the receipt. **There is no timeline, no help button, and no rate or tip when delivered** (rating and tip live only on the receipt screen, `order_receipt_screen.dart:287–292`).

**Change**

| # | Behaviour to build | Data | API | Priority | Owner |
|---|---|---|---|---|---|
| T1 | **Map on top + draggable sheet** (sheet starts at 55% height and drags to full). The map shows the restaurant, home and driver pins. The driver pin moves smoothly between updates (it does not jump). Before pickup, the map frames restaurant + home. After pickup, it frames driver + home. | `driverLat/Lng`, pickup and dropoff | ✅ | Launch | new (after A, if A touches this file) |
| T2 | **Timeline of 4–5 steps** with the time on each finished step. The current step pulses. A scheduled order adds "Booked for 12:30" as step 0. Pick-up orders replace "On the way" with "Ready to collect". | per-step times `status_history[{status, at}]` | ➕ (only the current `stage` exists) | Launch (without times), Next (with times) | new |
| T3 | **One status sentence per stage**, the same text as the floating card and the lock screen. Late case: when the window passes, change it to "Running a little late. New time 19:25–19:35", and never extend more than twice without offering help. *(HungerStation reviewers hated silent repeated extensions.)* | `dropoffEtaAt`, OrderArrival (A) | ✅ / A | Launch | A for the window logic, new for the UI |
| T4 | **"Help" button in the top bar**, always visible. Opens the stage-aware help sheet (§2.10). | — | — | Launch | new |
| T5 | **Delivered state:** a big tick, "Delivered at 19:14", the photo if left at the door, then **rate** (restaurant stars, driver stars, comment) and **tip** (if `tip_can_add_until` has not passed), then "Order again". | rating ✅, tip ✅ | ✅ | Launch | new |
| T6 | **Handover code moves into the driver card** ("Your code: 4821") and only shows once the driver has collected the order. The same rules as today. | ✅ | ✅ | Launch | new |
| T7 | **Connection lost:** keep the last state on screen with "Last update 19:02 · reconnecting" (already there). Add a manual "Refresh" if more than 2 min pass. | — | — | Launch | new |

---

### 2.9 Delivery moment

**HungerStation:** a push "Your rider is arriving", optional call or chat, then "Delivered", then a rating prompt.

**TastyLife now:** push and lock-screen updates exist. A handover code is read out at the door. Proof photo when left at the door.

**Change**

| # | Behaviour | API | Priority |
|---|---|---|---|
| D1 | **"Driver is close" push** when the driver is within about 500 m or 3 minutes. It opens tracking with the handover code showing. | needs a server event `driver_nearby` ➕ | Next |
| D2 | **Delivery failed** (customer not reachable): a full card with the plain reason (`delivery_failure.message`) and two buttons, "Call driver" and "Get help". | ✅ | Launch |
| D3 | **Rating prompt** the next time the app opens if the customer skipped it: a small sheet, shown once per order. | ✅ | Launch |

---

### 2.10 Problems and support

**HungerStation / sister apps, step by step**
1. From the order (in tracking or under Orders), tap **Help**.
2. The choices depend on the stage. *Before the kitchen starts:* "Cancel order", "Change address/items". *While on the way:* "Order is late", "Contact rider". *After delivery:* "Missing items", "Wrong items", "Food quality", "Never arrived", "Charged too much".
3. Missing or wrong: tick which lines and how many, then add a photo and a comment. Submit.
4. A clear result: "We've refunded X" or "We'll reply by 20:30". The case shows under the order with its status.
5. Live chat is the fallback, open 24/7. (Reviewers complain chats were closed before the problem was solved, so show a case reference and status the customer can come back to.)
6. Rules from the same company: free cancel in the first few minutes. Once an order is 20+ min past its promised time, it can be cancelled. Compensation can come as credit.

**TastyLife now**
- `screens/customer/help_support_screen.dart`: FAQ search, Call and Email channels, an "Order issue?" card for the **most recent** order with "Get help". That opens a sheet with "My order is late / Something is wrong / A problem with payment / Call us", which posts `POST /customer/orders/{id}/help` (topic + message) and returns a case reference.
- **The API also has `GET /customer/dispute-reasons`, `POST /customer/orders/{id}/disputes` (missing items, wrong items, quality, late, never delivered, overcharged) and `GET /customer/disputes`. The customer app does not use them** (only the help topic route).
- Cancel: allowed only while `placed` or `scheduled` (`can_cancel`). It is shown on tracking and the receipt.
- **[B]** is fixing support-screen bugs.

**Change**

| # | Behaviour to build | Data | API | Priority | Owner |
|---|---|---|---|---|---|
| S1 | **One "Get help" sheet tied to an order**, opened from tracking (T4), the receipt and the Orders list. Its choices depend on `status`: <br>• `scheduled/placed`: "Cancel order" (free), "Something else" <br>• `accepted…ready`: "Order is late" (only after the window has passed), "Change something" (opens the case form), "Something else" <br>• `dispatched/picked_up`: "Call driver", "Order is late", "Something else" <br>• `delivered` (within the dispute window): "Items missing", "Wrong items", "Food quality", "Never arrived", "Charged too much" <br>• `cancelled`: "Where is my refund?" | `status`, `can_cancel`, `dropoffEtaAt` | ✅ | Launch | new (after B finishes the help screen) |
| S2 | **Missing or wrong item form:** tick the lines with a count stepper, an optional photo, and a comment, then submit to `orders/{id}/disputes`. Result: "Case D-1042 opened. We'll reply by 20:30." | order `items[]`, dispute reasons | ✅ (photo upload ➕; send without a photo first) | Launch | new |
| S3 | **"My cases" list** in Account → Help: each case with its reference, order, reason, status and resolution. Tapping opens the detail. A push when the status changes. | `GET /customer/disputes` | ✅ (push ➕) | Launch | new |
| S4 | **Late rule shown, not hidden:** after the window passes by 20 min, offer "Cancel and refund" or "Keep waiting". | late cancellation by the customer | ➕ (cancel is only allowed while `placed` today) | Next | new + API |
| S5 | **Compensation credit** shown in Rewards as points with a reason ("Late order credit"). | loyalty ledger `reason` | ✅ (admin goodwill exists) | Next | new |
| S6 | **Live chat**: a case thread inside the app. | case comments for the customer | ➕ | Next | new + API |

---

### 2.11 Reorder

**HungerStation:** "Order again" from Home or Orders puts the same items in the bag and opens it, with notes on anything that changed *(check on a phone)*.

**TastyLife now:** "Reorder" on Home opens the restaurant only (`immersive_home_screen.dart:1431–1466`). If the branch no longer reaches the customer, a snackbar explains. The order lines returned by the API (`CustomerOrderResource.php:112–126`) carry **names only: no `item_id` and no modifier ids**, so the app cannot rebuild the bag. **[B]** has reorder bugs on its list.

**Change**

| # | Behaviour | Data | API | Priority | Owner |
|---|---|---|---|---|---|
| RO1 | One tap: build the bag from the old lines, call `cart/validate`, open the **bag** with notes ("2 items changed price", "Fries no longer available, removed"). If the bag already holds a different restaurant, ask first. If nothing is orderable, say so and open the restaurant. | `items[].item_id`, `items[].modifiers[].id`, `combo_id` | ➕ add to the order resource | Launch | API + new. Coordinate with **[B]**: B fixes today's bug, this replaces the behaviour. |
| RO2 | "Order again" button on every delivered order in Orders and on the receipt. | same | ➕ | Launch | new |

---

### 2.12 Orders tab

**HungerStation:** active orders on top (live status), then past orders with the restaurant, date, total and status, plus "Reorder" and "Help" on each.

**TastyLife now:** `features/orders/order_history_screen.dart` has "On its way" and "Past orders" sections, cards with the restaurant, item count, total and status (plain words), "Waiting for payment", and scheduled times. Tapping opens the receipt. Guest and empty states are good. **[B]** is fixing the Orders-tab bugs.

**Change** (after B merges): each past card gets **Reorder** (RO2) and **Help** (S1). Each active card shows the live sentence and window. Pull to refresh. "Load more" at the bottom (`Paged` exists). **Priority:** Launch.

---

### 2.13 Account and points

**HungerStation:** account with saved addresses, payment methods, membership, vouchers, help, settings and language. The membership offers free delivery.

**TastyLife now:** `account_profile_screen.dart` has personal info, addresses, order history, Loyalty & Rewards, language, appearance, notifications, help, legal, data export, log out and delete. `features/rewards/rewards_screen.dart` has the balance, its value, the ledger with "Show more", and referral. The membership upsell was removed because it has no backend (good).

**Change**

| # | Behaviour | API | Priority |
|---|---|---|---|
| A1 | **Points visible where they are useful:** the checkout switch (exists), a line on the delivered screen ("+120 points"), and a tier bar in Rewards ("350 pts to Gold") using `tier` / `next_tier` from `GET /customer/referral`. | ✅ | Launch for the delivered line, Next for the tier bar |
| A2 | **"My codes"**: the discount codes this customer can use, with a tap that applies one at checkout. | ➕ customer list of codes | Next |
| A3 | **Help → My cases** (S3). | ✅ | Launch |
| A4 | No membership until there is a backend. **Never** show a membership step at payment (C5). | — | rule |

---

### 2.14 Lock screen and widgets (Live Activity)

**HungerStation:** an iOS Live Activity on the lock screen and Dynamic Island showing the logo, status sentence, window and progress.

**TastyLife now:** already built. iOS `OrderLiveActivity.swift` + `CurrentOrderWidget.swift`, Android `OrderWidget.kt` + an ongoing notification. The fields are restaurant name, headline, ETA window, driver, vehicle, progress and on-time. The server pushes `orders/{id}/live-activity`.

**Change:** only that it says exactly what the in-app card says (§2.7 checklist). Show one activity per active order, at most 2. End it with "Delivered ✓" for 10 min. **Owner [A]**, Launch.

---

## 3. Shared building blocks (behaviour first)

Each block is built once in `apps/customer/lib/widgets/` and used everywhere. **The look follows today's TastyLife theme.** This list is about what each block does.

| Block | What it does | Used in |
|---|---|---|
| `RestaurantRow` | Name, cuisines, rating with count, time window, fee, offer label, closed state "Opens 18:00". Whole row tappable. Heart toggles favourite with an undo snackbar. | home, category lists, search, favourites |
| `EtaWindowText` | Turns `eta` or `dropoffEtaAt` into "25–35 min" or "19:10–19:20". **The only place** windows are worked out. | rows, menu header, checkout, card, tracking, lock screen |
| `AddStepper` | "+" that becomes "− n +". Handles adding straight away versus opening the options sheet. | menu rows, bag, upsell |
| `BagBar` | Bottom bar: count, total, minimum-order hint. Pops on add. | menu, search results |
| `OptionsSheet` | §2.3 behaviour (sheet, always-tappable Add, scroll to missing). | menu, bag edit, reorder fixes |
| `AddressSheet` | §2.1 F1. | header, checkout "Change" |
| `ActiveOrderCard` | §2.7 (built by **[A]**). | shell |
| `OrderTimeline` | §2.8 T2. | tracking, receipt |
| `HelpSheet` | §2.10 S1, with choices by stage. | tracking, receipt, orders |
| `FilterChips` | Single row that scrolls sideways. Results update in place and show a count. | home, category lists |
| `PlaceholderList` | Grey placeholder rows (row, rail, menu row, order card). Shimmer is off when the phone's "reduce motion" setting is on. | everywhere that loads |
| `EmptyState` | Picture + one sentence + one button. | bag, orders, search, cases, favourites |
| `ErrorRetry` | One sentence (from `api_error.dart`) + "Try again". Keeps old data on screen if there is any. | everywhere |
| `UndoSnack` | 4 s snackbar with Undo. | remove line, unfavourite, clear bag |
| `ChangeNotes` | Lists `cart/validate` `changes[]` in plain words. | bag, checkout, reorder |

---

## 4. Motion and feedback rules

1. **Every tap answers within 100 ms**: a press state, a light vibration for adds and confirms, a stronger one for "order placed", and an error buzz for a blocked Add.
2. **Durations:** small changes 150–200 ms; sheets 250–300 ms; page changes use the platform default. Nothing over 400 ms.
3. **The bag bar pops** (scale up a little and back, 200 ms) on add, and the number rolls up.
4. **No blank waits:** grey placeholders on first load. On refresh, keep the old content plus a thin progress line. Spinners are only allowed inside buttons ("Placing order…").
5. **The driver pin glides** between updates and does not jump. The timeline's current step pulses slowly (2 s).
6. **Collapsing header and sticky tabs** move with the finger, never on a timer.
7. **Respect "reduce motion"**: turn off shimmer, pulsing and carousel auto-advance.
8. **Never move content under the finger**: no list re-sort while it is being touched, and banners push content down only before the first scroll.
9. **Speed targets:** Home usable in under 2 s on a mid-range Android on 3G (catalogue cached on the phone and shown at once, then refreshed). A menu shows in under 1 s from cache. Add-to-bag never waits for the network.

---

## 5. Tap count targets (HungerStation level)

| Task | Target taps | TastyLife today |
|---|---|---|
| Open app → simple dish in bag | 2 (restaurant, "+") | 3+ (restaurant, dish, Add) |
| Dish with options → bag | 3–4 | 4–5 |
| Bag → order placed (cash, saved address) | 2 (Checkout, Place order) | 2 ✅ |
| Reorder last meal → placed | 3 (Order again, Checkout, Place) | 5+ (and items picked again) |
| Report a missing item | 4 (order, Help, Missing, tick + Send) | not possible in-app (only a general topic) |
| Change delivery address | 2 (address, pick) | 3+ (full page) |

---

## 6. API additions needed (for the backend owner)

| Field / route | Why | Size |
|---|---|---|
| `restaurants[]`: `delivery_fee_centimes`, `free_delivery_over_centimes`, `small_order_threshold_centimes` | fee on rows, bag hint (F3, R2) | S |
| `restaurants[]`: `logo_url` / `cover_url` | logo on rows and the order card | S |
| `restaurants[]`: `offers[]` + a customer offers list | offer labels, carousel (F4, F9) | M |
| menu: `popular_item_ids[]` | Popular section (R4) | S |
| order `items[]`: `item_id`, `combo_id`, `modifiers[].id` | real reorder (RO1) | S |
| order: `status_history[{status, at}]` | timeline times (T2) | S |
| `GET /customer/restaurants/{id}/ratings` (public, moderated) | Reviews tab (R6) | M |
| dispute photo upload | missing or wrong item proof (S2) | M |
| customer late-cancel rule | S4 | M |
| case comments for the customer + status push | chat and case updates (S3, S6) | M |
| `driver_nearby` event | D1 | S |

All of these are **Next** except the reorder ids, the fees and `status_history`. Those three are small and should land before launch.

---

## 7. Build order: 3 parallel work packages

Each package owns its own files, so no two packages edit the same file. Packages start only after the current workers merge the files they hold (shown as **waits for**).

### Package 1: Browse & menu
**Files:** `screens/customer/immersive_home_screen.dart`, `widgets/tasty_location_header.dart`, `screens/customer/restaurant_detail_screen.dart`, `screens/customer/customize_order_screen.dart` (becomes `OptionsSheet`), new `widgets/restaurant_row.dart`, `widgets/eta_window_text.dart`, `widgets/add_stepper.dart`, `widgets/bag_bar.dart`, `widgets/address_sheet.dart`, `widgets/placeholder_list.dart`.
**Order:** EtaWindowText + PlaceholderList → F10 home order + F2 + F8 → F1 address sheet → R1 add-from-row + BagBar (R2 without the threshold) → O1–O4 options sheet → F6 closed at the bottom → F7 Order again row (uses Package 2's reorder function) → R5 header line.
**Waits for:** **[A]** on `restaurant_detail_screen.dart` (Info tab and chips). **[B]** on the home reorder and favourites fixes. **[C]** for filters and search (F5 plugs into C's work, so do not edit `smart_search_screen.dart`, `explore_categories_screen.dart` or `category_restaurants_screen.dart`).

### Package 2: Bag, checkout, payment, reorder
**Files:** `screens/customer/cart_screen.dart`, `state/cart_controller.dart`, `state/basket_store.dart`, `features/checkout/pay_step.dart`, `features/checkout/order_payment.dart`, `features/checkout/checkout_issues.dart`, new `features/orders/reorder.dart` (one function: past order → bag → validate → change notes), new `widgets/change_notes.dart`, `widgets/undo_snack.dart`. `checkout_payment_screen.dart` **only after [A] merges** (C1, C4).
**Order:** B1–B4 bag → ChangeNotes → reorder function (RO1, uses a mock until the API ids land) → P1–P3 payment → C1, C4 checkout.
**Waits for:** **[A]** on `checkout_payment_screen.dart` and `checkout_controller.dart`. The API ids for reorder (backend, small).

### Package 3: After ordering (tracking, help, orders, account)
**Files:** `features/tracking/live_tracking_screen.dart`, `features/tracking/customer_map.dart`, `features/orders/order_history_screen.dart`, `features/orders/order_receipt_screen.dart`, `features/orders/order_rating_card.dart`, `screens/customer/help_support_screen.dart`, `data/api_engagement_repository.dart` (add the disputes calls), `features/rewards/rewards_screen.dart`, new `widgets/order_timeline.dart`, `widgets/help_sheet.dart`, `features/support/dispute_form.dart`, `features/support/my_cases_screen.dart`.
**Order:** HelpSheet + disputes repository → S2 form → S3 My cases → T4 help button → T1 map + sheet → T2 timeline (stage only) → T5 delivered state (rate + tip) → T6 code in the driver card → Orders cards (Reorder + Help buttons call Package 2's `reorder.dart`, which is read-only for Package 3) → A1 points line.
**Waits for:** **[B]** on `help_support_screen.dart`, `order_history_screen.dart` and the receipt fixes. **[A]** if A's active-order work touches `live_tracking_screen.dart` (A's API changes `OrderArrival` give the window used in T3).

### Shared-file rule
- `l10n/strings_fr.dart`, `l10n/strings_ln.dart`, `l10n/tr.dart`: every package adds **new keys only, at the end of the file, in a block marked with the package name**. This avoids merge conflicts. Each package writes English, French and Lingala at the same time. Lingala needs a native check before launch.
- `home_shell.dart` belongs to **[A]** (the active order card). No package edits it.
- `main.dart`, `pubspec.yaml` and build config belong to **[C]**.

### Launch line
Launch needs: F1, F2, F3, F6, F7, F8, F10, F5 (first three chips) · R1, R2, R5, R7 · O1–O4 · B1–B4 · C1–C5 · P1–P3 · §2.7 checklist (A) · T1–T7 · D2, D3 · S1–S3 · RO1, RO2 · Orders changes · A1 (line), A3 · plus the three small API additions in §6.
Everything else is **Next**.

---

## 8. Already being done: do not duplicate

| Worker | Item in this plan |
|---|---|
| **A** | §2.7 active order card, several orders, lock-screen sync (§2.14) · C2, C3 checkout totals and window · checkout map · R5 header/Info tab and chips · arrival window logic for T3 (`OrderArrival`) |
| **B** | bugs in support (S1 builds on B's fixed screen), legal, favourites (RestaurantRow heart uses B's fix), Orders tab (§2.12 builds on it), reorder bug (RO1 replaces the behaviour afterwards), dark mode |
| **C** | search, categories and moods (F5 filters, "Find My Craving" moving into search), location API (F1 uses it), build config |
