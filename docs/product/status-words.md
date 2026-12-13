# Order status words

One list, used by the API, the restaurant portal, the admin console and the
customer app's progress line (staging report P9, R8). Before, the same moment
had different names: the app said "Being prepared" for an order the portal
still called "Accepted", and admin said "At the customer" while the portal
said "On the way". The customer app's progress line had no "Ready" step.

| Status (API) | English | French | Customer progress line |
|---|---|---|---|
| `scheduled` | For later | Pour plus tard | "Booked for 12:30" (first step) |
| `placed` | Placed | Passée | Order received |
| `accepted` | Accepted | Acceptée | Accepted |
| `preparing` | Being prepared | En préparation | Being prepared |
| `ready` | Ready | Prête | Ready (pickup: Ready to collect) |
| `dispatched` | Driver assigned | Livreur attribué | Ready (the food still waits at the restaurant) |
| `picked_up` | On the way | En route | On the way |
| `picked_up`, driver at the door | At the customer | Chez le client | On the way |
| `delivered` | Delivered | Livrée | Delivered (pickup: Collected) |
| `cancelled` | Cancelled | Annulée | Cancelled (where it stopped) |

Where it lives:

- API: `OrderStatus::label()` and `OrderStatus::labelWith($deliveryStage)`
  (`apps/api/app/Domain/Orders/OrderStatus.php`); every `status_label` the
  portal and the console show comes from there. French in `lang/fr.json`.
- Admin console: `orderStatus.*` in `apps/admin/src/lib/i18n/*.json`
  (filters and lists); the delivery stage "At the customer" is `stage.arrived`.
- Restaurant portal: the order pill is the API's `status_label`; the board's
  columns group several statuses ("Accepted and being prepared", "On the way").
- Customer app: `OrderTimeline` (`apps/customer/lib/widgets/order_timeline.dart`)
  and the status names in the order history and receipt.

A new status, or a new word for one, changes all four places together.
