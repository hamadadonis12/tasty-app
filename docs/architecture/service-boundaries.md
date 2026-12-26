# Service boundaries

Tracker G-84, G-85, G-182, G-183, G-179, G-180, N-09, G-98, G-99, NF-055, NF-056, G-181, G-97.

TastyLife is one Laravel application and stays one for now. Splitting it
into services before the boundaries hold inside one codebase would turn
today's function calls into network calls with the same tangles, plus
partial failures. This page fixes the boundaries first: which module owns
which tables, which module may call which, every place that crosses a
boundary today and how each goes away, and the order in which modules can
later leave the monolith.

`apps/api/tests/Unit/Architecture/ModuleBoundariesTest.php` enforces it: it
reads every `use` statement under `app/Application` and `app/Domain` and
fails on a call this page does not allow. Today's exceptions are listed there
and below under the same names; the test also fails when one disappears, so
the list can only shrink. The same test, and a schema test, also hold the
data lines and the controllers to these rules: see
[Checks on data and endpoints](#checks-on-data-and-endpoints).

## Modules

| Module | Code (`app/Application/...`) | Owns these tables |
|---|---|---|
| **Identity** | `Accounts` | `users`, `otp_codes`, `pending_registrations`, `personal_access_tokens`, `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions`, `account_invitation_tokens`, `password_reset_tokens`, `sessions`, `admin_network_allowances`, `admin_access_requests`, `known_sign_in_devices`, `admin_roles` |
| **Customers** | `Customers` (except the files below), `Growth` | `customers`, `customer_addresses`, `customer_favourites`, `loyalty_entries`, `loyalty_tiers`, `referral_codes`, `referrals`, `discount_codes`, `discount_redemptions`, `voucher_batches`, `plus_plans`, `plus_subscriptions`, `plus_benefit_uses`, `reward_vouchers` |
| **Catalogue** | `Restaurants`, `Menus`, `Promotions`, `Ratings`, `Zones` (except `Zones/ZoneImpact`), `Customers/CatalogueCache`, `Customers/ServiceabilityService` | `restaurant_cuisines`, `restaurant_tags`, `menu_availability_windows`, `menu_combos`, `menu_combo_items`, `menu_item_photos`, `order_ratings`, `restaurants`, `restaurant_users`, `restaurant_user_branches`, `branches`, `branch_hours`, `branch_closures`, `branch_menu_items`, `menu_categories`, `menu_items`, `menu_item_modifier_groups`, `menu_item_modifiers`, `delivery_zones`, `delivery_zone_cells`, `delivery_zone_versions`, `promotions`, `promotion_events`, `restaurant_applications`, `cuisines`, `tags`, `restaurant_documents`, `restaurant_document_notices`, `restaurant_contracts`, `restaurant_contract_acceptances`, `restaurant_payout_accounts`, `offers`, `offer_redemptions`, `ad_banners`, `ad_banner_cities`, `ad_banner_zones`, `ad_banner_daily_stats`, `branch_special_days`, `menus`, `branch_menus` |
| **Ordering** | `Orders`, `Pricing`, `Customers/OrderPlacement`, `Customers/CartValidator`, `Customers/QuoteBook` | `orders`, `order_items`, `order_item_modifiers`, `order_events`, `order_quotes`, `order_adjustments`, `delivery_fee_rules`, `tax_rates`, `busy_fee_rules` |
| **Payments** | `Payments`, `Settlements`, `Wallet` | `payments`, `payment_events`, `wallet_accounts`, `wallet_transactions`, `wallet_entries`, `wallet_transfers`, `wallet_cards`, `commission_rules`, `settlement_statements`, `settlement_lines`, `settlement_adjustments`, `reconciliation_reports`, `reconciliation_mismatches`, `driver_cash_entries`, `fleet_cash_entries`, `order_cancel_requests` |
| **Fulfilment** | `Deliveries`, `Dispatch`, `Handover`, `Earnings` | `deliveries`, `delivery_events`, `dispatch_offers`, `dispatch_attempts`, `dispatch_attempt_rejections`, `handover_codes`, `handover_attempts`, `driver_earnings`, `delivery_failures`, `call_sessions`, `call_signals`, `delivery_chat_messages`, `order_chat_messages` |
| **Drivers** | `Drivers` | `drivers`, `driver_vehicles`, `driver_documents`, `driver_kyc_events`, `driver_locations`, `driver_location_history`, `driver_document_notices`, `driver_agreements`, `driver_agreement_acceptances`, `driver_payout_accounts`, `driver_online_sessions`, `fleet_partners`, `fleet_members`, `driver_shifts`, `fleet_shift_targets`, `fleet_driver_invites`, `driver_shift_requests`, `fleet_driver_notes` |
| **Notifications** | `Notifications`, `Devices` | `device_tokens`, `device_accounts`, `push_results`, `user_notifications`, `broadcasts`, `live_activity_tokens`, `marketing_segments`, `marketing_campaigns`, `marketing_variants`, `marketing_runs`, `marketing_messages`, `marketing_test_recipients` |
| **Support** | `Support`, `Disputes` | `support_teams`, `support_team_members`, `support_sla_targets`, `support_cases`, `support_case_events`, `help_articles`, `disputes`, `dispute_events`, `dispute_photos`, `support_chats`, `support_chat_messages`, `support_canned_replies` |
| **Risk** | `Risk` | `risk_flags`, `risk_events`, `promo_uses`, `risk_blocks`, `risk_decisions`, `device_integrity_checks`, `app_attest_keys` |
| **Reporting** | `Reporting`, `Zones/ZoneImpact` | none: reads, from the replica where there is one |
| **Partners** | `Partners` | `partner_apps`, `partner_app_restaurants`, `partner_api_keys`, `partner_webhook_endpoints`, `partner_webhook_deliveries` |
| **Integrations** | `Integrations` | `pos_connections`, `pos_orders`, `pos_menu_imports`, `pos_idempotency_keys` |
| **Platform** | `Audit`, `Events`, `Realtime`, `Features`, `Monitoring`, `Cities`, `Money`, `Settings`, `Privacy` | `audit_logs`, `outbox_messages`, `realtime_events`, `feature_overrides`, `feature_city_overrides`, `idempotency_keys`, `cities`, `districts`, `exchange_rates`, `platform_settings`, `status_alerts`, `status_incidents`, `status_incident_updates`, `consents`, `admin_cities`, `sent_emails`, and the framework's own: `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations` |

Three files sit in the `Customers` namespace but belong to Ordering or
Catalogue (the test maps them by file). Moving them is a rename with no
behaviour change, left for when Ordering is extracted.

"Download my data" is put together by Customers, but other modules keep
part of it (the notifications inbox and push devices, help requests,
ratings). Each of those modules writes a `Privacy\PersonalDataSection` and
registers it under the `privacy.personal_data` tag; the export asks
`Privacy\PersonalData` for them all, so it never reads another module's
tables (staging QA Q2). A module that starts keeping something new about a
person adds a section, and its key to the export's list
(`Customer\AuthController::export`, so the API document describes it).

The architecture tests read this table: every table the migrations create
must be in it (`CrossModuleForeignKeysTest`), and a new table is given an
owner by adding it here.

## Allowed calls

A module may call its own code, the Platform, and:

| Module | May call |
|---|---|
| Identity | - |
| Catalogue | Identity (approving a restaurant application invites its owner, G-120) |
| Customers | Identity, Risk (promotion limits per phone and number on discount codes and referrals, enterprise gaps B4) |
| Ordering | Customers (cart pricing, loyalty at checkout), Catalogue (menu, stock, opening hours), Risk (flags on placement and cancellation, G-118) |
| Payments | Ordering (a confirmed payment releases a held order, `OrderPayments::paid`, tracker RM-21), Risk (promotion limits per mobile-money number, B4; blocks on wallet transfers), Identity (the one-time code that confirms a wallet transfer), Customers (finding a wallet transfer's recipient by phone number, and the short name shown for them; [wallet](../ops/wallet.md)) |
| Fulfilment | Drivers, Catalogue, Risk (failed handover codes, G-118) |
| Drivers | Identity |
| Notifications | - |
| Support | - |
| Risk | - |
| Reporting | everything, read-only |
| Partners | Identity, Catalogue, Ordering - read-only: the partner API's orders and menus (G-126). Its webhooks read the outbox (Platform), never another module's code |
| Integrations | Identity, Catalogue (store status, busy mode, pauses, dish availability, menu push), Ordering (accept, refuse, kitchen stages - through `OrderStateMachine`), Partners (keys, webhook endpoints and sending), Fulfilment and Drivers read-only (the courier's first name and vehicle in courier events). See [POS API](../integrations/pos-api.md) |

Any module may use any module's **Domain value types** (`OrderStatus`,
`DeliveryStage`, `PhoneNumber`...): they are the shared language, and the
same values appear in the event schemas in `docs/events`.

Calls in the other direction - a downstream module telling an upstream one
to change - are what domain events are for: the upstream module consumes the
event instead.

## Ports: asking without calling

A module that needs an answer from modules it may not call declares an
interface of its own, and a module that may read them implements it; the
container joins the two (`AppServiceProvider`). The asking module imports
only its own interface, so the boundary holds.

| Port (owner) | Answered by | What it answers |
|---|---|---|
| `Notifications\BroadcastAudience` | `Reporting\BroadcastRecipients` | Who a message to many customers or drivers reaches (G-127, #51): logins that are not suspended, customers who turned offers on, people in a city. When Notifications leaves, this becomes a call to that read model. |
| `Notifications\CampaignAudience` | `Reporting\CampaignRecipients` | Who a marketing campaign reaches (close-out): customers who agreed to offers and match a segment's rules (city, zone, orders, spend, cuisine, language, platform, points tier), their time zone and first name, and who an automated campaign should write to now (a bag left, a first order, gone quiet, a birthday). |
| `Notifications\CampaignAttribution` | `Reporting\CampaignOrders` | Which customers ordered within 24 hours of a campaign message, per A/B variant (close-out). |
| `Domain\Restaurants\CommissionInForce` | `Settlements\CommissionCoverage` | Whether a restaurant has a commission rule in force (QA S2): the console refuses to set a restaurant live without one, lists those without one on the finance page and counts them on the overview. Commission rules are Payments' data; the interface is in Domain so Catalogue and Reporting ask without importing Payments code. |
| `Settlements\PayoutDestinations` | `Reporting\DriverPayoutDestinations` | Where a driver's statement is paid, masked (G-121): Payments writes it on the statement when issued and when paid; the accounts belong to Drivers. |
| `Restaurants\StorefrontFees` | `Pricing\StorefrontFeeQuote` | The lowest delivery fee and the minimum order on a restaurant's menu page (QA TL-029); on each restaurant row the delivery fee to the customer's point and the small-order threshold (`toCell`), and the minimum order and small-order fee (`forDropoff`), from the fee rules checkout uses. |
| `Menus\PopularDishes` | `Orders\OrderedDishes` | A menu's most-ordered dishes in the last 30 days (`popular_item_ids`), counted from Ordering's orders for Catalogue's menu. |
| `Promotions\RestaurantDiscountCodes` | `Growth\LiveRestaurantCodes` | The discount codes tied to a restaurant that can be used now, with their limits, for the offers on the restaurant list, the menu and the Deals list (plan F4, `Promotions\RestaurantOffers`). Read on every request, never cached with the list. |
| `Ratings\ReviewerNames` | `Customers\ReviewerShortNames` | How a comment on the Reviews tab names its writer (plan R6): a first name and an initial, "Amani K.", or nothing. Never a full name, a phone number or an id. |
| `Deliveries\DropoffPoints` | `Orders\OrderDropoffs` | The map point of an order's drop-off, for "Your driver is close" (plan D1). Only the point, never the address text. |
| `Orders\DriverCallWindow` | `Deliveries\DeliveryCalls` | Until when the customer may call the order's driver in the app (`calls_allowed_until` on the customer's order and tracking, docs/ops/in-app-calls.md), by the rule the call endpoint checks, so the call-back row and the endpoint agree. |
| `Realtime\StaffBranches` | `Restaurants\RestaurantAccess` | Which branches' realtime feeds a restaurant member may join (G-181). Stays a synchronous read: a subscription needs the answer now. |
| `Notifications\OrderUpdatePreferences` | `Customers\OrderUpdateSettings` | Whether a customer left "Order updates" on (`customers.notify_order_updates`), so a support case update (plan S3) reaches their phone the way order pushes do. The inbox entry is kept either way. |
| `Orders\DeliveryEstimates` | `Deliveries\OrderDeliveryEstimates` | The drop-off estimate of an order's live delivery, from which the arrival window and the late cancel-and-refund rule (plan S4, `Orders\LateCancellation`) are worked out. |
| `Domain\Disputes\MoneyGivenBack` | `Disputes\DisputeMoneyGivenBack` | What a customer already had back on an order (settled reports, or a payment going back in full), asked by Payments before a support chat gives a whole payment back (security review): a report settled in points plus the full payment came to more than was paid. In Domain so Payments asks without importing Support code. |
| `Partners\DedicatedEndpoints` | `Integrations\PosEndpointRules` | Whether a POS connection's webhook endpoint may still be sent a delivery (the connection is on, the event still chosen, a new order not too old). The partner sender asks it instead of the app's scopes. |
| `Partners\OutboxListener` | `Integrations\PosEventFanout` | The outbox events the partner fan-out read, handed on in the same transaction, so the POS module turns them into POS events without a second outbox reader. |
| `Integrations\StoreControls` | `Integrations\CurrentStoreControls` | Busy mode, pauses and dish snoozes for the POS API, on today's branch fields. To be answered by Catalogue's busy-mode service once the restaurant operations work provides one. |
| `Domain\Customers\PlusCharges` | `Payments\PlusPayments` | Charging a phone for a TastyLife Plus membership, through the same mobile-money gateway as orders (docs/ops/tastylife-plus.md). In Domain so Payments answers without importing Customers code; the outcome comes back as `PlusPaymentSucceeded` / `PlusPaymentFailed`. |
| `Domain\Drivers\DriverCards` | `Drivers\CustomerFacingDrivers` | What a customer may see of the driver bringing their order - first name, vehicle model and plate - for the iPhone Live Activity and the order push (Notifications). The interface is in Domain because Drivers may not import Notifications code; Notifications no longer reads the `drivers` table itself. |

## Cross-module calls: none left (G-181)

No direct cross-module calls remain. The eleven that were listed here (and
in the test's `KNOWN_EXCEPTIONS`, now empty) were removed in tracker G-181
and G-97, in one of three ways:

| Was | What it did | Now |
|---|---|---|
| OrderStateMachine → PaymentService | A cancelled order stops its waiting payment or flags it for refund | `OrderCancelled` event; `Payments\PaymentsFollowOrder` |
| DeliveryStateMachine → OrderStateMachine | Picked up / delivered / cancelled by an admin moves the order | `DeliveryPickedUp`, `DeliveryDelivered`, `DeliveryCancelledByOperations`; `Orders\OrderFollowsDelivery` |
| OfferAcceptance → OrderStateMachine | Assignment moves the order to dispatched | `DeliveryAssigned`; `Orders\OrderFollowsDelivery` |
| OfferSweeper → OrderStateMachine | An order nobody would carry is cancelled (`no_driver`) | `DeliveryFoundNoDriver` (sent with the delivery locked and checked still waiting); `Orders\OrderFollowsDelivery` |
| FailedDeliveries → OrderStateMachine | A resolved failed delivery cancels its order (`delivery_failed`, G-131) | `FailedDeliveryResolved`; `Orders\OrderFollowsDelivery` |
| DeliveryStateMachine → LoyaltyLedger, Referrals | Points and the referral reward on delivery | Written by Ordering when it moves the order to delivered (`OrderFollowsDelivery::delivered`); Ordering may call Customers |
| KycService → DeliveryStateMachine | A suspended driver's delivery goes back to dispatch | `DriverRemovedFromDispatch` (offers closed) and `DriverLostApproval` (deliveries reassigned); `Dispatch\DeliveriesFollowDriver` |
| DriverSignup → OtpService | Driver sign-up sent its code through the customers' sender | Moved: `Accounts\OtpService` belongs to Identity, with `otp_codes` and `pending_registrations` (proving a phone is not about customers) |
| EventBus → PushNotifier | The realtime feed also triggers pushes | `PushRequested`, `OfferMade`, `OrderStatusShown`; `PushNotifier` listens and decides what to push |
| RealtimeAudiences → RestaurantAccess | Who may listen to a restaurant's feed | A port: `Realtime\StaffBranches`, answered by `RestaurantAccess` |

### Cross-module events (in-process)

The events are in `app/Events` and implement `ModuleEvent`. Every listener
is listed, in the order it runs, in `App\Providers\ModuleListeners`;
discovery is off, so nothing else listens. They are the same moves the
future consumers of the outbox topics will make (strangler step 1 below),
done in-process today:

- **They run at once, inside the sender's transaction.** A failing listener
  rolls the sender's change back, exactly as the direct call did
  (`tests/Feature/Architecture/ModuleEventsTest.php` proves it for a
  cancellation). Nothing is lost between the two halves, so no follow-up
  job is needed.
- **They keep the lock order** of [locking.md](locking.md). Cancelling an
  order first sends `OrderCancelling`, on which Fulfilment locks the order's
  live delivery rows, and only then locks the order. Events from Fulfilment
  are sent while it holds the delivery row, so Ordering's listener takes the
  order after it.
- **They carry ids and plain values**, never models: the shape they keep
  when the listener's module moves out (checked by `ModuleEventsTest`).
- **Listeners live in the module that reacts**, so the call rules of the
  boundaries test apply to them like to any other code.

| Event | From → to | Listener (runs in this order) |
|---|---|---|
| `OrderCancelling` | Ordering → Fulfilment | `DeliveriesFollowOrder::lockLiveDeliveries` (locks only) |
| `OrderCancelled` | Ordering → Fulfilment, Payments | `DeliveriesFollowOrder::close` (delivery, offers, drivers freed), then `PaymentsFollowOrder::orderCancelled`, then `PromoLimits::orderCancelled` (Risk: its promotions are given back to the per-phone limits, B4), then `PlusBenefits::onOrderCancelled` (Customers: its TastyLife Plus free delivery and points voucher come back) |
| `OrderCancelled` | Ordering → Fulfilment, Payments | `DeliveriesFollowOrder::close` (delivery, offers, drivers freed), then `PaymentsFollowOrder::orderCancelled`, then `WalletFollowsOrder::orderCancelled` (the part paid from the wallet goes back to it), then `PromoLimits::orderCancelled` (Risk: its promotions are given back to the per-phone limits, B4) |
| `WalletPaymentRequested` | Ordering → Payments | `WalletFollowsOrder::paymentRequested` takes the part of a new order paid from the wallet, in the placement's transaction; a refusal (not enough money, wallet off) rolls the order back ([wallet](../ops/wallet.md)) |
| `DeliveryAssigned`, `DeliveryPickedUp`, `DeliveryDelivered` | Fulfilment → Ordering | `OrderFollowsDelivery` moves the order forward; on delivered, loyalty points and the referral reward |
| `DeliveryCancelledByOperations`, `DeliveryFoundNoDriver`, `FailedDeliveryResolved` | Fulfilment → Ordering | `OrderFollowsDelivery` cancels the order |
| `DriverRemovedFromDispatch`, `DriverLostApproval` | Drivers → Fulfilment | `DeliveriesFollowDriver` closes offers, reassigns deliveries |
| `DriverMoved` | Drivers → Fulfilment | `DriverApproach` marks a delivery the first time its driver is within 500 m of the drop-off (plan D1) |
| `DriverNearby` | Fulfilment → Notifications | `PushNotifier::onDriverNearby` tells the customer "Your driver is close" |
| `PushRequested`, `OfferMade`, `OrderStatusShown` | Platform → Notifications | `PushNotifier` |
| `PaymentFailed` | Payments → Risk | `TrustSignals::paymentFailed` counts it for the "failed payments" velocity rules (B4) |
| `PlusPaymentSucceeded`, `PlusPaymentFailed` | Payments → Customers | `PlusMembership::onPaymentSucceeded` starts or renews a TastyLife Plus membership; `onPaymentFailed` ends a first request (docs/ops/tastylife-plus.md) |
| `DriverLocationMocked` | Drivers → Risk | `TrustSignals::driverLocationMocked` counts made-up positions and flags the driver (B4) |
| `CallRinging`, `CallStopped` | Fulfilment → Notifications | `PushNotifier` rings the other person's phones for an in-app call, or stops them ringing ([in-app-calls.md](../ops/in-app-calls.md)) |
| `SupportCaseChanged` | Support → Notifications | `PushNotifier::onSupportCaseChanged` tells the customer their problem report or message moved on or was answered (plan S3): inbox always, push unless order updates are off; type `support.case_changed`, a tap opens My cases |
| `OrderEstimateChanged` | Ordering → Notifications | `PushNotifier` updates the iPhone Live Activity with the arrival window from the kitchen's prep time (`KitchenEstimate`) |
| `RestaurantContractAccepted` | Catalogue → Payments | `Commission::onContractAccepted` makes the commission rule settlements use take the accepted contract's rate (or notes a difference in the audit log) |

Crossings done with an event held until the commit and then queued:

| Event | From → to | What it does |
|---|---|---|
| `App\Events\OrderBecameReady` | Ordering → Fulfilment | A ready order is dispatched |
| `App\Events\TipConfirmed` | Ordering → Fulfilment | A tip paid after delivery (tracker #54) is recorded in the driver's earnings by `App\Listeners\RecordTipForDriver` |

A tip chosen at checkout needs no event: the earnings ledger records it with
the delivery, reading the order through the delivery's own relation. The
cash a driver collects (order total plus that tip) is worked out inside
Fulfilment (`HandoverService::cashDue`), not asked of Ordering.

## Cross-module writes today, and the plan for each

The calls above go through the owner's code. These write another module's
**table** directly, which is what stops a module being moved out:

| Writer | Table written (owner) | Status |
|---|---|---|
| Order placement | `branch_menu_items` stock (Catalogue) | **Fixed (NF-055):** through `Menus\BranchStock::take()` |
| Order placement | `customer_addresses` instructions (Customers) | **Removed (G-174):** checkout instructions stay with the order's address snapshot and no longer overwrite the saved address |
| Order cancellation | `branch_menu_items` stock back (Catalogue) | **Fixed (NF-055):** through `Menus\BranchStock::giveBack()` |
| Order cancellation (was `OrderStateMachine::closeLiveDeliveries`) | `deliveries`, `delivery_events`, `dispatch_offers` (Fulfilment), `drivers.idle_since` (Drivers) | **Fixed (G-97):** Ordering sends `OrderCancelled`; Fulfilment closes its own delivery and offers (`Deliveries\DeliveriesFollowOrder`) inside the same transaction, and frees drivers through Drivers. The lock order is kept by `OrderCancelling` |
| Delivery, dispatch and handover | `drivers.idle_since`, `drivers.availability` (Drivers) | **Fixed (G-97):** through `Drivers\DriverAvailability` (free from now, free keeping one's place, busy, offline); the boundaries test fails if code outside Drivers writes those columns. Later: "who is free for dispatch" can move to a Fulfilment-owned table fed by driver location and `delivery.*` events |
| Handover (`HandoverService`) | `orders.cash_collected_*` (Ordering) | Payments records cash on delivery from `delivery.stage_changed` (to `delivered`) |
| KYC decision (`KycService`) and expired documents (`DocumentExpiry`) | `dispatch_offers` (Fulfilment) | **Fixed (G-181):** `DriverRemovedFromDispatch`; Fulfilment closes the offers |
| Order placement | locks `customers` row (Customers) | A lock, not a write; goes with the loyalty call when Customers moves |

**NF-056, fixed.** `order_events.actor_id` and `delivery_events.actor_id`
held a customer, driver or user id depending on `actor_type`, so nothing
could join them without knowing three other modules' tables. Every actor is
a login, so `actor_user_id` now always names `users.id`, with a foreign key;
older rows were filled in by the migration
(`2026_12_04_110000_history_rows_name_the_acting_login.php`, tested in
`HistoryActorTest`). `actor_id` is still written for one release and read by
nothing; the next release drops it.

## Checks on data and endpoints

Calls between modules are only half of a boundary. Three more ratchets
(tracker N-09, G-84, G-182) work like the call check: today's crossings are
frozen in a list, a new one fails, and one that has gone must be taken off
the list, so each list only shrinks.

| Check | Where | What fails | Frozen on 2026-12-05 |
|---|---|---|---|
| Reading another module's data | `ModuleBoundariesTest`, `DATA_EXCEPTIONS` | Code under `app/Application` or `app/Http` that uses another module's model (`App\Models\...`) or names its table in `DB::table`, `join` or `from`, unless its module may call the owner | 94 reads |
| Endpoints calling other modules | `ModuleBoundariesTest`, `HTTP_MODULE`, `HTTP_EXCEPTIONS` | A controller, resource or middleware calling Application code of a module that the module it serves may not call. Every file under `app/Http` is mapped to a module; a new file must be added | 13 calls |
| Foreign keys across modules | `tests/Feature/Architecture/CrossModuleForeignKeysTest.php`, `KNOWN` | A new foreign key from one module's table to another's, read from the live test schema | 87 keys, 42 of them to `users` |

What counts:

- Owners come from the [Modules](#modules) table above. Platform tables
  (cities, audit log, outbox...) may be read and pointed at by everyone.
- The acting login, `users`, may be read by every module's code: every
  request carries one, and every history row names it (NF-056). A service
  that leaves gets the id from the token and asks Identity for anything else.
  Foreign keys to `users` still count, because a split database cannot keep
  them.
- A module may read the data of the modules it may call (Allowed calls).
  That is a step back from the rule for a service that has left - "nobody
  else reads its tables" - and is accepted while there is one database
  ([decisions](decisions.md)); the module's reads go when it moves out.
- Not seen: relations reached through one's own model (`$order->delivery`)
  and table names inside raw SQL strings. The foreign key check covers the
  schema side of those.

## Moving to services: the strangler steps

The outbox (`docs/events`, audit G-87) is what makes each step safe: every
module boundary that a call crosses today already has the event that will
replace it, published in the same transaction as the change.

1. **Consume our own events in-process.** A `domain-events` queue worker
   reads the `tastylife.*` topics and runs the consumers listed above, still
   inside the monolith. Each synchronous call in the tables above is replaced
   by its consumer one at a time, with the old call removed in the same
   change (the boundaries test then requires removing the exception).
2. **Notifications first out** (lowest risk, already half out:
   `apps/push-notifications`). It consumes `order.status_changed`,
   `delivery.assigned`, `delivery.stage_changed` and decides what to push.
   Owns `device_tokens`, `user_notifications`, `live_activity_tokens` (iPhone
   Live Activity cards, updated on each order and delivery change).
3. **Payments.** Consumes `order.placed` (amount due), `order.status_changed`
   (cancelled: stop or refund) and `delivery.stage_changed` (delivered: cash
   collected). Publishes `payment.status_changed`, which Ordering already
   gets today; when extracted, Ordering releases a held mobile-money order on
   it instead of Payments calling `OrderPayments::paid`. Owns `payments`,
   `payment_events`. Which ways to pay checkout offers is asked of Payments
   by the HTTP layer (`PaymentOptions`), not by order placement, so Ordering
   never calls Payments.
4. **Fulfilment (dispatch).** The busiest write path. Consumes
   `order.status_changed` (to `ready`: dispatch; to `cancelled`: close),
   `driver.kyc_status_changed`; reads driver positions. Publishes
   `delivery.created`, `delivery.assigned`, `delivery.stage_changed`. Owns
   the Fulfilment tables and the "free for dispatch" table above.
5. **Catalogue.** Read-heavy, already cached; behind its own read replica
   first (audit G-81), then a service. Ordering calls it synchronously for
   cart pricing and stock (a request needs the answer), so its API is a
   small, versioned HTTP contract with the timeouts and circuit breaker of
   audit G-96.
6. **Ordering and Customers** stay together longest: checkout needs prices,
   stock, loyalty and the order in one transaction. They split only once
   stock reservation is an explicit step (reserve, confirm, release).

Which future service consumes which event:

| Event (topic) | Notifications | Payments | Fulfilment | Ordering | Customers (loyalty) | Reporting |
|---|---|---|---|---|---|---|
| `order.placed` (orders) | yes | yes | | | | yes |
| `order.status_changed` (orders) | yes | cancelled | ready, cancelled | | delivered, cancelled | yes |
| `delivery.created` (deliveries) | | | | | | yes |
| `delivery.assigned` (deliveries) | yes | | | dispatched | | yes |
| `delivery.stage_changed` (deliveries) | yes | delivered (cash) | | picked up, delivered | | yes |
| `driver.kyc_status_changed` (drivers) | yes | | suspended, rejected | | | yes |
| `payment.status_changed` (payments) | yes | | | yes | | yes |

Rules for each step: a service owns its tables and nobody else reads them;
other data arrives by event or through the owner's API; consumers are
idempotent by event `id`; and the per-order key keeps an order's events in
order across all topics.
