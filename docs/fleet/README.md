# Fleet partners

Courier companies whose own drivers deliver TastyLife orders, the way
talabat, HungerStation and Jahez work with logistics partners. TastyLife
keeps dispatch, the customer, the restaurant and the money; the fleet runs
its people: who is on the road, when, and the cash they carry.

## Who does what

| | TastyLife (admin console, **Fleet partners**) | The fleet (fleet portal) |
|---|---|---|
| The company | Creates it, edits it, suspends and reactivates it | Sees its name and city |
| Logins | Creates the first owner; adds or removes anyone | Owners invite and remove dispatchers and owners |
| Drivers | Moves an approved driver to a fleet, or back to TastyLife | Adds its own new sign-ups (still waiting for approval, same city); pauses, resumes, lets go |
| Papers (KYC) | Decides, as for every driver | Sees each driver's papers and when they run out |
| Orders | Dispatch offers them as to any driver | Sees its drivers' orders live; may hand one back before pickup |
| Shifts | - | Books drivers for hours; says how many drivers it wants each hour |
| Cash | Records what the fleet hands in | Records cash a driver gives the fleet |
| Money | Pays the drivers' weekly statements (to the fleet) | Sees the next payout estimate and the weekly statements (owners only) |

A fleet can never take an approved TastyLife driver by itself, and never
decides a driver's papers.

## Dispatch rules

`DriverEligibility` offers an order to a fleet's driver only when:

- the fleet is **active** (a suspended fleet's drivers get nothing, at once);
- the fleet has **not paused** that driver;
- if the fleet turned **"orders only during a booked shift"** on, the driver
  is inside a booked shift (`no_booked_shift` otherwise);
- and every rule that applies to any driver (papers, city, zone, vehicle,
  cash limit, fresh location...).

A driver the fleet lets go becomes `unassigned`: no orders until TastyLife
moves them to its own drivers or to another fleet.

## Cash

Drivers take cash at the door as always (`driver_cash_entries`, kind
`collected`). A fleet may collect it from its drivers at the hub:

1. The fleet records the hand-in on the driver's page. The driver's balance
   goes down (`handed_to_fleet`) and the fleet's goes up (`fleet_cash_entries`,
   `received`), in one transaction, never more than the driver holds.
2. The fleet hands the cash to TastyLife; finance records it on the fleet's
   page in the console (`handed_in`, needs the fleet and finance permissions).

Cash still held by the drivers or the fleet is shown as taken off the next
payout. Drivers over their city's cash limit get no cash orders, as everyone.

## Money

Each driver's weekly statement (`settlements:generate`) stays the record. The
fleet's **Cash and payouts** page adds its drivers' statements up per week,
and estimates the next one from what was earned since the last statements,
minus the cash still held. An administrator marks statements paid as today.

## Portal

`apps/fleet`, Next.js, the same security model as the restaurant portal:
every API call on the server, the token in an httpOnly cookie, 12-hour
sessions. English and French; French is the default.

- **Live map**: drivers on the map (late in tomato, delivering in saffron,
  free in mint, idle in amber), each order's stage, the minutes left, cash to
  collect, call or message the driver, hand an order back; "Needs you now"
  lists late orders, cash over the limit, phones without a position and long
  idle drivers. Refreshed every 10 seconds.
- **Drivers**: figures for the last 7 and 30 days, papers, cash held, next
  shifts; add, pause, resume, let go, record a cash hand-in. A driver who
  is let go, or moved by TastyLife to another fleet or to its own drivers,
  loses every shift with the old fleet that has not ended yet (one under way
  ends at once); past shifts stay as they were.
- **Shifts**: drivers needed against booked, hour by hour, the worst gap
  named; book and cancel shifts; set the drivers needed per hour.
- **Cash and payouts** and **Team**: owners only.

The live map's pictures come from OpenStreetMap by default (free, no key, for
low traffic with the credit shown), dimmed in dark mode. CARTO's basemaps, the
first default, now need a key: without one every picture reads "API key
required". Set `FLEET_MAP_TILE_URL`, `FLEET_MAP_ATTRIBUTION` and Caddy's
`FLEET_MAP_TILE_ORIGINS` for a provider under contract.

## Setting it up

1. DNS: point `FLEET_HOST` (for example `fleet.tastylife.cd`) at the server and
   set it in `deploy/.env`. The API's invitation links use `FLEET_PORTAL_URL`
   (defaults to `https://$FLEET_HOST`).
2. Release. The migration adds the `fleet_manager` account type and the
   `admin.fleet.manage` permission (Super admin and City manager have it).
3. In the console, **Fleet partners** → create the fleet with its owner's
   email. The owner sets a password from the email and signs in.
4. Move the fleet's drivers to it from the fleet's page.

## Endpoints

`routes/api_fleet.php`: `GET /fleet/me`, `/fleet/live`,
`/fleet/deliveries/{id}`, `/fleet/drivers`, `/fleet/drivers/{id}`,
`/fleet/shifts`, `/fleet/money` (owner), `/fleet/members` (owner); writes for
drivers, shifts, targets, messages, cash and members. Admin:
`/admin/fleets...`. All are in the OpenAPI document.

## Not in this release

- The driver app does not show shifts yet: drivers see them from the fleet.
- A fleet cannot set its own pay rates: TastyLife's rates apply.
- Fleet invoices and VAT documents: the drivers' statements are the record.
