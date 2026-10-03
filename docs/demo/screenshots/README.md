# Portal screenshots

Taken by Chrome during `scripts/demo/end-to-end.sh`, from the running portals
against a seeded database — not mockups, and not staged. Every figure in them
came from the API at the moment the picture was taken.

| File | What it shows |
| --- | --- |
| `owner-dashboard.png` | The branch as the owner sees it when they sign in |
| `owner-orders.png` | The live queue, with the customer's new order beside the seeded ones |
| `owner-order.png` | One order: what was actually ordered, and the stages the backend allows |
| `owner-reports.png` | The day's counts and takings, after the delivery finished |
| `owner-second-account.png` | A different owner, who cannot see Burger Lab at all |
| `admin-overview.png` | The platform: orders, dispatch health, drivers, restaurants |
| `admin-awaiting-dispatch.png` | Orders the kitchen finished that no driver is carrying |
| `admin-deliveries.png` | Deliveries filtered to Delivered, including the one from this run |
| `admin-audit.png` | Who did what, under the names that did it |

Re-running the script replaces them.

The Customer app's screenshots, from an iOS Simulator, are in
[apps/customer/docs/screenshots](../../../apps/customer/docs/screenshots).
