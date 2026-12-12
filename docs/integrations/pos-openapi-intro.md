The API a restaurant's till (POS) - or an ordering aggregator such as Deliverect - uses to work with TastyLife orders.

TastyLife sends events (new orders, changes, cancellations, couriers, store status) to the POS's webhook address, signed with HMAC-SHA256. The POS answers through this API: it accepts or refuses orders, moves them through the kitchen, sets busy mode and pauses, pauses dishes, and sends its whole menu.

Every call names a **location** (`/pos/locations/{location}`): a restaurant branch connected to your POS. Authenticate with a partner API key (`Authorization: Bearer tlp_...`). Send an `Idempotency-Key` header on writes so a retry is safe.

The full developer guide - quick start, events with examples, signature checks in Node, PHP, Python and C#, the menu format, errors, limits, versioning and the go-live checklist - is docs/integrations/pos-api.md.
