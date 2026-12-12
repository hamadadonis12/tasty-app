# Restaurant operations: what Deliverect and TryOrder do, and what TastyLife builds

Written 12 Dec 2026 for the restaurant-ops close-out (opening hours, busy mode, automatic
acceptance, menus that differ per branch). Only public pages were read; no account or login was
used. Each point says where it comes from. Where a page did not say something, this note says so
instead of guessing.

## 1. Opening hours

What the leaders do:

- Deliverect: a location has weekly opening hours, and a day can have more than one slot ("use
  the + icon to add more hours, such as after a break in service"). Hours can be set per sales
  channel, but only for accounts with many locations.
  Source: <https://help.deliverect.com/en/articles/7978981-configure-opening-hours-for-a-location>
- Deliverect's ordering-experience API sends hours as a list of `{dayOfWeek, startTime, endTime}`
  in local 24-hour time; Saturday 09:00-17:00 and 19:00-22:00 is two entries. It asks the
  ordering app to tell the customer whether they cannot order because of opening hours or because
  of a temporary closure.
  Source: <https://developers.deliverect.com/v3.0-ordering-experience/docs/how-to-handle-store-opening-hours>
- Deliverect "Special hours": a named entry for one location with a start and end date. Either
  "Closed" for the whole period or "Custom hours" for chosen days. It replaces the normal week for
  that period only; normal hours apply again the next day. Entries can be copied to other
  locations.
  Source: <https://help.deliverect.com/en/articles/7978993-set-special-hours>
- Deliverect lists "special hours replace regular hours" as one of the usual reasons a shop shows
  as closed, next to busy mode and wrong hours.
  Source: <https://help.deliverect.com/en/articles/8443323-find-out-why-a-store-is-closed>
- Deliverect: separate menus may exist per fulfilment type (delivery, pickup, eat-in), with
  different prices and availability. The page does not describe separate *opening hours* for
  delivery and pickup.
  Source: <https://developers.deliverect.com/docs/multiple-menus>

What TastyLife does now:

- Several slots per day per branch (this existed: `branch_hours`, several rows per weekday).
- New: a separate delivery schedule and a separate pickup schedule. A channel with no rows of its
  own follows the general schedule, so nothing changes for a branch that never sets them.
- New: special days (a date with its own slots, or closed all day), for all orders or for delivery
  or pickup only. A special day replaces the week's slots for that date only.
- Temporary closures (existed) now end by themselves at the chosen time; the portal shows when it
  reopens, and the moment it reopens is written to the audit log.
- The customer API keeps `branch.state` and `branch.opening_hours` exactly as before, and adds
  `delivery_hours`, `pickup_hours`, `special_days` and `pickup_state`.

## 2. Busy mode and pausing

What the leaders do:

- Deliverect has two tools: busy mode adds preparation time to new orders, and "close stores"
  takes no new orders. You choose the extra time yourself. The store does **not** reopen by itself;
  someone must press Open.
  Source: <https://help.deliverect.com/en/articles/7978972>
- In Deliverect's Delivery Manager App, busy mode adds the chosen time to new orders only; closing
  asks how long and why; the app reminds staff when a store has been closed for over two hours.
  Source: <https://help.deliverect.com/en/articles/7979072>
- Deliverect's channel API has three states: `ONLINE`, `BUSY` (stays open, ASAP not possible, a
  `delay` in minutes is added to the pickup time) and `PAUSED` (temporarily closed).
  Source: <https://developers.deliverect.com/reference/post-busy-mode>
- Lightspeed's guide to Deliverect: closing per channel or all channels, reopened by hand; prep
  time 0-90 minutes, 10 by default.
  Source: <https://o-series-support.lightspeedhq.com/hc/en-us/articles/31329315466651-Managing-busy-times-with-Deliverect>

What TastyLife does now:

- One tap: busy +15, +30 or +45 minutes, or pause for 15, 30 or 60 minutes or for the rest of the
  day. The portal shows a countdown.
- Unlike Deliverect, both **end by themselves** (a forgotten pause is the most expensive mistake a
  small kitchen makes). The end is recorded in the audit log as "ended by itself", next to who
  started it.
- Customers see "Busy (+N min)" or "Paused, opens at ..." (`state.code` = `busy` / `paused`).

## 3. Automatic acceptance

What the leaders do:

- Deliverect: auto-accept is set per location ("Received in Deliverect", "Received in POS", or
  manual).
  Source: <https://support.slerp.com/knowledge/auto-accept-orders-on-deliverect>
- Deliverect's Delivery Manager App: one "Automatically accept orders" switch, which applies to
  **all** channels at once.
  Source: <https://help.deliverect.com/en/articles/7979322>
- It only works while the app is open in the foreground; Deliverect controls automatic printing
  only for its own app.
  Source: <https://help.deliverect.com/en/articles/8596419-orders-faqs>
- With a till (TouchBistro example), accepting an order is also what prints it at the kitchen
  printers; some channels make staff choose a preparation time while accepting.
  Source: <https://help.deliverect.com/en/articles/7979285>

What TastyLife does now:

- Per branch, switched on by the owner; an administrator can force it on or off for a branch
  (the owner then sees that it is set by TastyLife).
- Only inside the branch's opening hours for that order's channel, only for the channels chosen
  (delivery, pickup), never while paused or for an order still waiting for its mobile-money
  payment.
- Accepted on the server, not by an open tablet, so it works when the portal is closed. A
  minute-by-minute sweep catches anything the first attempt missed.
- The order carries the preparation time it was accepted with (the branch's default, or the time
  set for automatic acceptance).
- The kitchen screen still rings once for each automatically accepted order and prints its ticket
  when automatic printing is on for that screen.

## 4. Menus that differ per branch

What the leaders do:

- Deliverect: several menus (breakfast, lunch, dinner); duplicate a menu ("- Copy" is added to the
  name); "Manage availability" links a menu to several locations; menu scheduling sets which menu
  is live by day and time.
  Source: <https://help.deliverect.com/en/articles/8464191-menus-faqs>
- Deliverect: an item can carry extra fields filtered by location, location group, channel or tag,
  for price, tax, visibility, name, description and image.
  Source: <https://help.deliverect.com/en/articles/7978996-customize-an-item-for-a-location-or-channel>

What TastyLife does now:

- Several menus per restaurant. Each branch is given one or more menus; a menu given to several
  branches is shared, so one edit changes it everywhere.
- A branch may set its own price for a dish and its own availability (availability per branch
  existed). The customer menu, the basket check, the locked quote and the order all use the
  branch's price.
- Copy a menu (to give one branch its own version), and give a menu serving times (a breakfast
  menu, 07:00-11:00).
- The existing menu of every restaurant becomes "Main menu", given to all its branches, so nothing
  changes for customers on the day this ships.
- Not done: per-branch prices for options/extras and for combos (combos keep one bundle price);
  per-branch names, photos or tax.

## 5. TryOrder

TryOrder ("Order", Riyadh) sells branded ordering websites and apps to restaurants. Public detail
on its restaurant tools is thin:

- A company profile lists delivery, pickup, curbside and table orders, POS integration (Foodics),
  multi-channel order acceptance and a customisable menu; it does not mention opening hours, busy
  mode, automatic acceptance or printing.
  Source: <https://startup-seeker.com/company/tryorder~online>
- Foodics' page on the Order integration: syncing pulls all branches and menu items from Foodics
  into Order; orders are sent to Foodics either automatically or by hand. Per-branch prices,
  opening hours and busy mode are not described.
  Source: <https://help.foodics.com/hc/en-us/articles/5070934015644-Order>
- Deliverect lists a two-way integration with Order (Middle East): orders into the POS, status
  updates back, menus managed from the POS.
  Source: <https://www.deliverect.com/integrations/order>
- Its iPad app "Order Manger" is described only as receiving orders online.
  Source: <https://apps.apple.com/us/app/order-manger/id1664767820>

So TryOrder's public material confirms the multi-branch, multi-channel shape but gives no detail
to copy. The design above follows Deliverect where it is documented and departs from it where a
small Kinshasa kitchen is better served (busy mode and pauses end by themselves).
