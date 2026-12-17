# TastyLife Fleet portal

The portal for TastyLife's logistics partners: courier companies whose own
drivers deliver TastyLife orders. See `docs/fleet/README.md` for what a fleet
can do and how money and cash move.

- Live map: the fleet's drivers, their orders, late deliveries and what needs someone now.
- Drivers: figures, papers, cash held, pause, resume, let go, record a cash hand-in.
- Shifts: drivers needed against booked, hour by hour; booking and cancelling.
- Cash and payouts (owners): next payout estimate, weekly statements, cash held.
- Team (owners): dispatchers and owners, invited by email.

```
pnpm --filter fleet dev      # http://localhost:3003, API at TASTYLIFE_API_URL
pnpm --filter fleet test
```

Settings: `TASTYLIFE_API_URL` (required in production), `FLEET_MAP_TILE_URL`
and `FLEET_MAP_ATTRIBUTION` (a map provider under contract; the default is
CARTO's dark basemap, free with attribution for modest use).
