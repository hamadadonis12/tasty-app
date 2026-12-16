# TastyLife Plus and the points rules

TastyLife Plus is a paid membership: free delivery and extra points. The
points rules decide how points are earned, what they are worth, when they
run out and what they buy. Both are set in the admin console; nothing here
needs a deploy to change.

## Where things are set

| What | Console page | Who |
|---|---|---|
| Plans: price, length, free delivery rules, points multiplier, other perks | **TastyLife Plus** → Plans | `admin.growth.manage` |
| Members: give a trial or a gift, extend, cancel | **TastyLife Plus** → Members | `admin.growth.manage` |
| Paying on or off, reminder days, grace days | **TastyLife Plus** → Settings | `admin.growth.manage` |
| Points per 1,000 FC, point value, Plus multiplier, tiers, expiry, what points buy, limits, on/off | **Points rules** | `admin.growth.manage` |

Every save is in the audit trail with what it was before
(`settings.loyalty.changed`, `settings.plus.changed`, `plus_plan.created`,
`plus_plan.updated`, `plus.granted`, `plus.extended`, `plus.cancelled`,
`plus.ended`, `loyalty_tier.updated`).

## Paying for Plus

No mobile-money provider is connected yet. Until one is:

- the app shows **Coming soon** where the pay button will be;
- administrators can still give Plus as a **trial** or a **gift**, with an
  end date, from the Members page.

The paid flow is built on the same payments module as orders
(`PaymentService::startPlus`, purpose `plus`). It switches on when both are
true:

1. a provider is connected (the Settings card shows "Provider connected");
2. an administrator turns **Customers can pay** on.

A payment confirmed by the provider starts the membership; a renewal adds
the next period straight after the last one. A first payment nobody approves
lapses after the wait time (30 minutes by default).

## Renewals, reminders and ends

`plus:run` runs every 15 minutes:

- reminds members a few days before the end of their period (3 by default);
- at the end of a paid period, asks for the next payment on the member's
  phone and keeps the membership on for the grace days (3 by default) while
  it waits;
- ends trials, gifts, cancelled memberships and renewals that were not paid.

A member who cancels keeps the benefits until the end of the period already
paid for; nothing more is charged. An administrator can also end a
membership at once.

Reminders are messages about something the customer has, never marketing:
they go to the inbox and phone only while the customer's **Order updates**
switch is on. With it off nothing is sent; the Plus page in the app shows the
dates.

## Free delivery at checkout

Free delivery applies when the order is a delivery, the food is at least the
plan's minimum, the restaurant is in one of the plan's cities and zones (all,
when none are chosen) and the month's free deliveries are not used up
(months follow Kinshasa's calendar). The plan chooses which fees it waives:
the delivery fee, the small-order fee, the busy-time fee.

- It is worked out after the restaurant's own offer: a free-delivery offer
  leaves nothing to waive.
- Checkout shows it as its own line with the saving; a customer who is not a
  member is shown what Plus would have saved on that order.
- **TastyLife pays for it, never the restaurant.** The order keeps its fees
  (the driver is paid as usual) and the waiver is a discount of its own,
  `orders.plus_discount_centimes`. Restaurant statements are unchanged.
- A cancelled order gives its free delivery back.

## Points rules

Defaults (in `config/growth.php`) are what the app did before the page
existed: 10 points per 1,000 FC of food, a point worth 1 FC, no expiry.

- **Earning**: on the food after discounts, when the order is delivered. The
  tier multiplier applies, then the Plus multiplier for a member (the plan's
  own, or the rules' "Plus multiplier"), then the cap per order.
- **Spending**: at checkout, at the point value, up to the limits (points per
  order, share of the food).
- **What points buy**: money off at checkout (the quick amounts the app
  offers), and, when switched on, a **free-delivery voucher** for a set number
  of points. The voucher is used by itself on the next delivery that still has
  a delivery fee, shows at checkout as its own line, and comes back if that
  order is cancelled (until its date). TastyLife pays for it
  (`orders.voucher_discount_centimes`).
- **Expiry**: with "Points expire after N months", each line of points runs
  out N months after it was earned, for whatever is still unspent; spending
  uses the oldest points first. `loyalty:expire-points` writes the expiry
  (a ledger line "expired") every night at 02:30. The app warns about points
  running out within the warning days (30 by default).
- **Off switch**: with points switched off, nothing is earned or spent;
  balances are kept.

## Settings the owner must choose

- Make the first plan (price, length, benefits) on the Plus page, and keep it
  inactive until ready.
- When a mobile-money provider is connected, turn **Customers can pay** on.
- Choose the expiry rule, if any, and tell customers before turning it on.
