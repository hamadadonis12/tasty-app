# TastyLife - enterprise readiness gap list

Audit date: 12 Dec 2026. Code read: `origin/release/tracker-close-out` at `0d983e20` (read-only, via `git show` / `git grep`). The work in progress in `/home/claude/wt/co-*` (closeout/admin-advanced, covers-and-ads, after-ordering, customer-browse, live-activity-v2, driver-redesign-v2, restaurant-ops, restaurant-portal-advanced, pos-integration, portal-redesign) is counted as **Being built now**. It is not counted as Exists.

Compared with: Deliverect, talabat, HungerStation, Uber Eats, Glovo, Jahez. Market: DR Congo (CDF/USD, M-Pesa / Orange Money / Airtel Money, French / Lingala).

**How to read the tables**

- **Status:** Exists (in the branch and working end to end) · Being built now (one of the worker branches above) · Partial (some of it is there; what is missing is named) · Missing.
- **Priority:**
  - **Launch-blocker:** do not take real money or real customers without it.
  - **First 90 days:** needed to compete and to run the business properly once live.
  - **Later:** a growth or scale feature.
- **Effort:** S is up to about 3 days for one engineer, M is 1-3 weeks, L is more than 3 weeks.
- **Decision?** Whether a provider must be chosen, or the owner must decide, before the work can start.
- **File paths:** paths under `api/` are `apps/api/app/...` unless the full path is given.

---

## 1. Organisation structure

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Restaurant → branches | Every leader; Deliverect manages multiple locations | **Exists**: `Models/Restaurant.php`, `Models/Branch.php`, staff limited to chosen branches (`Http/Api/V1/Owner/StaffController.php` `branch_ids`) | - | - | No |
| Brands / franchise groups (one company owns several brands; a franchisee runs branches of someone else's brand; reports and settlement at group level) | Deliverect multi-brand and virtual brands; talabat/Uber Eats group accounts | **Missing**: no brand, group or franchise entity in the migrations. One login can belong to several restaurants (`Models/RestaurantUser.php`), but there are no group reports or group statements | First 90 days | M | Owner: does the commercial model need franchise settlement? |
| Menus that differ per branch | Deliverect: one menu published to many locations, with overrides per location | **Partial / Being built now**: `Models/BranchMenuItem.php` and `Application/Menus/BranchStock.php` exist; multi-branch menus are in closeout/restaurant-ops | - | - | No |
| Restaurant roles | Owner, manager, cashier/kitchen | **Exists**, basic: owner and staff (`Domain/Accounts/Role.php`) with 10 owner permissions. There is no manager role and no custom role | First 90 days | S | No |
| **Admin roles with only the access each job needs** (support agent, finance, operations, city manager, marketing) | Standard at every leader | **Partial**: about 40 admin permissions exist (`Domain/Accounts/Permission.php`), but there is only **one** admin role and it receives `Permission::cases()`, i.e. everything (`Role.php` `defaultPermissions`). `Admin/AccountController.php` can only give or remove that one role. So every support agent can reveal customer contacts, export data, verify payouts and change pricing. Admins are also not limited to a city | **Launch-blocker** | M | Owner: the list of roles |
| Admin 2FA | Standard | **Exists**: TOTP (`Application/Accounts/TwoFactor.php`, `Totp.php`), enforced for admins (`Http/Middleware/RequireTwoFactorForAdmins.php`), plus VPN / allowed-network access (`RequireAllowedAdminNetwork.php`, `docs/ops/admin-vpn.md`) | - | - | No |
| Admin single sign-on (Google Workspace / Microsoft Entra, SAML/OIDC) | Usual for enterprise back offices | **Missing** (no SAML, OIDC or Socialite in `apps/api`) | First 90 days | M | Owner: which identity provider |
| Audit trail | Standard | **Exists**: `Application/Audit/AuditLogger.php`, append-only, archived and verified (`Console/Commands/VerifyAuditArchive.php`) | - | - | No |

## 2. Payments

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| **Live mobile-money collection** (M-Pesa, Orange Money, Airtel Money) | Glovo/Jahez/talabat take local wallets live | **Partial**: the methods, flow, webhooks and state machine exist (`Domain/Payments/PaymentMethod.php`, `Application/Payments/PaymentService.php`, `Http/Api/V1/Payments/PaymentWebhookController.php`). The only gateways are `Infrastructure/Payments/SimulatedPaymentGateway.php` and `UnconfiguredPaymentGateway.php`, so **no real money can move**. Behind the `mobile-money-payments` flag | **Launch-blocker** | L | **Provider (G-57)**: an aggregator or direct operator contracts |
| Refunds through the gateway | Automatic refunds to the original method | **Partial**: `Jobs/RefundPayment.php` and `PaymentGateway::refund()` exist, plus "refunded by hand" (`Admin/FinanceController.php` `refundedByHand`). They only work once a real gateway exists. Auto-refund rules are being built in closeout/after-ordering | Launch-blocker (with the gateway) | S | Same provider |
| Cash on delivery | Standard in this region | **Exists**: `Domain/Orders/OrderPaymentMethod.php`, `Application/Settlements/DriverCashLedger.php`, `CashCatchUp.php` | - | - | No |
| Cards (Visa/Mastercard, Apple Pay / Google Pay) | Every leader | **Missing** | First 90 days | M | Provider; choose hosted fields or a redirect so the platform stays out of PCI card-data scope (SAQ A) |
| Customer wallet / store credit (refunds as credit, top-up) | talabat pay, Uber Cash, HungerStation wallet | **Missing**: no wallet or credit tables. Support "goodwill" gives loyalty **points**, not money (`Admin/CustomerGoodwillController.php`, `Application/Customers/LoyaltyLedger.php`) | First 90 days | M | Owner: whether holding customer money needs a licence (DRC central bank e-money rules) |
| Gift cards | Uber Eats, Glovo | **Missing** | Later | M | Depends on the wallet |
| Customer tax receipt | A receipt with the restaurant's and the platform's tax details | **Partial**: there is a PDF receipt in the app (`pdf`/`printing` in `apps/customer/pubspec.yaml`) and tax rates are worked out (`Models/TaxRate.php`). Company details are placeholders (`apps/customer/lib/config/company_details.dart`, RM-05). Business details and the time zone are missing from the receipt (TL-041) | **Launch-blocker** (see DGI below) | M | Owner: company details, tax number (NIF) |
| **DGI "facture normalisée"** (invoices issued through a fiscal electronic device connected to the tax authority, for the platform's commission and fee invoices) | Required by law in DRC | **Missing**: settlement statements are plain PDFs (`Application/Settlements/StatementDocuments.php`, `Support/Pdf/SimplePdf.php`). Under the DRC rules a plain PDF from an ERP is not enough | **Launch-blocker** | L | **Provider + tax adviser**: an approved invoicing system (e-MCF) or the DGI e-DEF platform; and who invoices the food (the restaurant or TastyLife) |
| Restaurant payouts | Automatic weekly payouts with statements | **Partial**: statements are generated (`Application/Settlements/SettlementGenerator.php`) and the money is paid by hand (`FinanceController::markPaid`). Restaurants have **no payout-account table** (drivers do: `Models/DriverPayoutAccount.php`) | First 90 days (manual is acceptable at launch) | M | Provider (mobile-money B2C payouts or a bank) |
| Driver payouts | Daily or instant payout (Glovo, Uber) | **Partial**: payout accounts are verified (`Admin/DriverPayoutController.php`); paying is manual | First 90 days | M | Same provider |
| Reconciliation | Orders vs payments vs the provider's settlement file | **Partial**: internal daily three-way check (`Application/Settlements/Reconciliation.php`, which "never moves money"). There is no import of the provider's statement or settlement file | Launch-blocker (with the gateway) | M | Provider file format |
| Multiple currencies | - | **Exists**: CDF/USD (`Domain/Shared/Currency.php`, `Application/Money/ExchangeRates.php`) | - | - | No |

## 3. Pricing

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Delivery fee by zone and distance | Standard | **Exists**: `delivery_fee_rules` with zone, base fee, a charge per ring of distance, distance bands and a maximum (`Application/Pricing/DeliveryPricing.php`, admin `pricing/page.tsx`) | - | - | No |
| Minimum order and small-order fee | Standard | **Exists**: `minimum_order_centimes`, `small_order_threshold/fee` in the same table | - | - | No |
| Busy-time pricing (surge by time of day and by demand) | Uber, Glovo, talabat | **Exists**: `Application/Pricing/BusyTimePricing.php`, `Models/BusyFeeRule.php`, with a driver share | - | - | No |
| Service fee (a percentage or flat platform fee) | talabat, HungerStation, Uber Eats | **Missing**: no `service_fee` anywhere | First 90 days | S | Owner: the fee policy |
| Price locked at checkout | Standard | **Exists**: `Application/Customers/QuoteBook.php`, `Models/OrderQuote.php` | - | - | No |
| Free or reduced delivery for subscribers | talabat pro, HungerStation Plus | **Missing** (depends on the subscription, §5) | Later | S | - |
| Commission rules per restaurant | Standard | **Exists**: `Application/Settlements/Commission.php`, `Models/CommissionRule.php` | - | - | No |

## 4. Dispatch and fleet

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Automatic assignment with scoring | Standard | **Exists**: `Application/Dispatch/DispatchRanker.php` (fixed order, explainable), `DispatchService.php`, `OfferSweeper.php`, H3 hexagon grid (`docs/architecture/h3-dispatch.md`) | - | - | No |
| Batching (one driver carries 2 orders) | Uber, Glovo, talabat | **Exists**, behind a flag: `Application/Dispatch/DeliveryGrouping.php` (2 orders at most, per city) | - | - | No |
| Arrival-time prediction | Machine-learned, using traffic and kitchen preparation time | **Partial**: a grid estimate (`Infrastructure/Dispatch/H3GridRouteEstimator.php`) shown as a window (`Application/Orders/OrderArrival.php`). Preparation time is not learned per restaurant, there is no traffic data, and estimates are not compared with actual times afterwards | First 90 days | M | Maybe a routing provider (Google Routes / OSRM) |
| Demand heatmap for drivers | Glovo "zone insights", Uber heatmap | **Missing** in the driver app. A live operations map for admins is **being built now** (closeout/admin-advanced) | First 90 days | M | No |
| Driver shifts / slot booking | Glovo, talabat (book a slot) | **Partial** (Dec 2026): fleet partners book their drivers' shifts and may require them (`Application/Drivers/DriverShifts.php`); TastyLife's own drivers still simply go online, and the driver app does not show shifts yet | First 90 days | M | Owner: open log-in or booked slots |
| Incentives / bonuses / quests | Glovo "Challenges", Uber quests | **Missing**: pay is a fixed rate (`Application/Earnings/PayoutRates.php`) plus tips and the busy-fee share | First 90 days | M | Owner: budget |
| Fleet partners (third-party courier companies, their own sub-accounts) | talabat, HungerStation, Jahez (logistics partners), Deliverect dispatch to other fleets | **Exists** (Dec 2026): fleet portal `apps/fleet` (live map, drivers, shifts, cash and payouts, team) and the console's Fleet partners page. See `docs/fleet/README.md` | - | - | No |
| **Driver cash limit** (stop sending cash orders to a driver holding too much cash until they hand it in) | Glovo, talabat in cash markets | **Partial**: the cash ledger, hand-in and catch-up exist (`DriverCashLedger.php`, `FinanceController::storeCashHandIn`). `Application/Dispatch/DriverEligibility.php` has **no cash check** | **Launch-blocker** (cash is the main way people pay) | S | Owner: the limits |
| Proof of delivery, handover code | Standard | **Exists**: `Application/Handover/HandoverService.php`, `Application/Deliveries/DeliveryProofs.php` | - | - | No |
| Failed delivery handling | Standard | **Exists**: `Application/Deliveries/FailedDeliveries.php` | - | - | No |

## 5. Customer growth

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Subscription (talabat pro, HungerStation Plus) | talabat pro gives free delivery, exclusive discounts and 24/7 pro support. HungerStation Plus has passed 10 million subscribers | **Missing** | Later (First 90 days if the competition has one) | L | Owner, and recurring mobile-money billing (provider) |
| Referrals | Standard | **Exists**: `Application/Growth/Referrals.php` | - | - | No |
| Loyalty points and tiers | talabat rewards | **Exists**: `Application/Growth/LoyaltyTiers.php`, `LoyaltyLedger.php` | - | - | No |
| Discount codes and vouchers | Standard | **Exists**: `Application/Growth/DiscountCodes.php` (limits per customer, first order only). Vouchers are being built in closeout/admin-advanced | - | - | No |
| Group orders (a shared basket) | Uber Eats | **Missing** | Later | L | No |
| Scheduled orders | Standard | **Exists**: `Application/Orders/OrderScheduling.php` | - | - | No |
| Reorder, favourites, a home page for each customer | Standard | **Partial / Being built now**: favourites exist; personal home, deals and 2-tap add are in closeout/customer-browse | - | - | No |
| Segments, campaigns, automations | Standard | **Being built now** (closeout/admin-advanced: `SegmentRules.php`, `Campaigns.php`, `RunMarketingTriggers.php`). Depends on consent (§10) | - | - | - |

## 6. Restaurant growth and restaurant tools (Deliverect-style)

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Sponsored listings paid by restaurants (pay per click or a daily budget, self-serve) | Uber Eats: restaurants pay per click on listings at the top of the home feed and target by location, order history and dietary preferences | **Partial / Being built now**: admin-placed ad banners (closeout/covers-and-ads: `Application/Promotions/AdBanners.php`) and admin `Promotion` placements (`Application/Promotions/ExploreRanking.php`). There is **no restaurant self-serve buying and no charge** taken from the restaurant's statement | First 90 days | M | Owner: the pricing model |
| Self-serve offers from restaurants | Standard | **Being built now** (closeout/restaurant-portal-advanced) | - | - | No |
| Reports, reviews, bulk menu, kitchen printing | Deliverect sends orders to the kitchen printer and screen | **Being built now** (closeout/restaurant-portal-advanced) | - | - | No |
| Opening hours, busy mode, automatic acceptance | Deliverect | **Being built now** (closeout/restaurant-ops). Busy mode, closures and hours already exist in part (`Application/Restaurants/BranchState.php`, `BranchSchedule.php`) | - | - | No |
| Sending orders into restaurant tills (POS) | Deliverect sends orders into POS systems such as Toast, Square, Clover and Lightspeed | **Partial / Being built now**: a read-only partner API with webhooks exists (`docs/api/partner.md`, `Application/Partners/*`). Order injection is in closeout/pos-integration | - | - | Owner: which POS vendors to approach first |
| Store monitoring (alert when a tablet is offline or orders go unaccepted) | Deliverect "Sentinel" 24/7 store monitoring | **Partial**: unaccepted orders are cancelled automatically (`Console/Commands/CancelUnacceptedOrders.php`). There is no "branch device offline" alert | First 90 days | S | No |

## 7. Support

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Help centre content | Standard | **Exists**: `Models/HelpArticle.php`, admin create/edit/delete (`routes/api_catalogue_growth.php` help-articles) | - | - | No |
| Tickets with response-time targets | Standard | **Exists**: `Application/Support/SupportCases.php`, `Models/SupportSlaTarget.php`, `Models/SupportTeam.php`, `Console/Commands/FlagSupportBreaches.php` | - | - | No |
| In-order help with automatic refund rules | talabat, HungerStation | **Being built now** (closeout/after-ordering) | - | - | - |
| Live support chat | talabat pro 24/7 chat | **Being built now** (closeout/admin-advanced) | - | - | - |
| Chatbot / automated first answer | talabat, Uber | **Missing** | Later | M | Provider (LLM or a bot vendor) |
| Call centre (a phone line, calls routed to agents and logged against the order) | Standard in Africa / the Gulf | **Missing**. In-app driver↔customer calls exist (`packages/tastylife_calls`, `docs/ops/in-app-calls.md`). Number masking is not chosen (G-56, `Infrastructure/Providers/NullPhoneMasker.php`) | First 90 days | M | **Provider (G-56)** |

## 8. Trust and safety

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Fraud rules | Machine-learned risk scores | **Partial**: 4 rules with an admin review queue and holding orders before dispatch (`Application/Risk/RiskRules.php`, `Models/RiskFlag.php`). No scores, and no rules for velocity, payment failures or refund abuse | First 90 days | M | No |
| Device identification | Device fingerprinting | **Partial**: an install id per device, and a rule for many accounts on one install (`shared_device`, `Application/Devices/DeviceRegistry.php`). No OS-level attestation (Play Integrity / App Attest) | First 90 days | M | No |
| Promo abuse | Limits per device and per phone number | **Partial**: limits per customer and first order only (`DiscountCodes.php`). Not limited by device or phone number, so new accounts get around them | First 90 days | S | No |
| Account takeover protection | OTP, risk-based checks on new devices | **Partial / mostly there**: OTP sign-in, login limits, progressive delay, recognising known devices and networks (`Support/Security/LoginLimits.php`, `ProgressiveDelay.php`, `KnownSignIns.php`). No "new device signed in" message to customers | First 90 days | S | No |
| Driver fraud (GPS spoofing, wrong handover codes) | Standard | **Partial**: rule for failed handovers. No mock-location detection | First 90 days | S | No |

## 9. Platform

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Feature flags | Standard | **Exists**: gradual rollout by percentage plus a switch per city (`Application/Features/FeatureFlags.php`, `Admin/FeatureController.php`) | - | - | No |
| Remote config for the apps (change copy, limits or flags without a release) | Standard | **Partial**: server-side `PlatformSetting` and flags. The apps have no remote config, and flags do not reach them | First 90 days | S | No |
| Force update | Standard | **Exists**: `Http/Api/V1/System/AppVersionController.php`; both apps check it (`apps/customer/lib/api/app_version.dart`, `apps/driver/lib/app/app_version.dart`). The versions are environment values (`config/app_versions.php`), not an admin setting | - | S (admin setting) | No |
| Product analytics events (funnel, retention) | Standard | **Missing**: no analytics SDK in `apps/customer/pubspec.yaml` or `apps/driver/pubspec.yaml`. Admin numbers come from the database only (`Application/Reporting/BusinessAnalytics.php`) | **First 90 days** (S to start) | M | Provider (Firebase Analytics, PostHog, …) |
| BI / data warehouse | Standard | **Partial**: CSV exports (`Application/Reporting/Exports/AdminExports.php`) and Kafka events (`Infrastructure/Kafka/*`). The team chose **no warehouse** (`docs/architecture/decisions.md` line 174) | First 90 days | M | Owner: revisit that decision |
| Public status page | Standard | **Missing** (only internal monitoring: `docs/ops/monitoring.md`, `slo.md`) | First 90 days | S | Provider (e.g. a hosted status page) |
| Rate limits | Standard | **Exists**: about 20 named limits (`Providers/AppServiceProvider.php`: login, OTP, cart, partner, webhooks, …) | - | - | No |
| API versioning | Standard | **Exists**: `/api/v1`, `docs/api/versioning.md`, `Http/Middleware/MarkDeprecated.php`, `docs/api/changelog.md` | - | - | No |
| Public developer portal (documentation, sandbox keys, test webhooks) | Deliverect, Uber Eats | **Partial**: partner documentation and event schemas (`docs/api/partner.md`, `docs/api/partner-events/*`), an OpenAPI export (Scramble). Not public, no sandbox for partners to sign up and test themselves | Later | M | No |
| Monitoring and tracing | Standard | **Exists**: Prometheus/Grafana/Loki/Alloy (`deploy/monitoring/*`), request IDs and traces (`Support/Tracing/Trace.php`) | - | - | No |

## 10. Compliance (DRC)

| Capability | Leaders have / law requires | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| **Consent** (explicit, provable, can be withdrawn; marketing opt-in separate) | The DRC Digital Code (Law 23-010) forbids processing without prior explicit consent that can be proven and withdrawn | **Partial**: only acceptance of the terms is recorded (`migrations/2026_12_02_150000_record_terms_acceptance.php`). There is **no marketing or notification consent, and no consent history**, and campaigns are being built now | **Launch-blocker** (before campaigns go live) | S-M | Owner / lawyer: the consent wording |
| Data export and account deletion | Standard | **Exists**: `Customer/AuthController::export` (G-128), `Application/Customers/AccountDeletion.php` | - | - | No |
| Data retention, encryption | Standard | **Exists**: `docs/ops/data-retention.md`, `docs/security/encryption.md`, encrypted phone numbers and addresses | - | - | No |
| Declaration to the regulator, transfers abroad | Under the Digital Code, all processing must be declared, and transfers abroad need an authorisation. The regulator (APD) has not been set up, and ARPTIC is acting in its place for now | **Missing** (hosting location and declaration not recorded) | Launch-blocker (paperwork) | S | **Owner / lawyer** |
| Privacy policy with the real company | Standard | **Partial**: `docs/store/privacy-policy.md`, `apps/customer/lib/legal/privacy_policy.dart`. Company details are placeholders (RM-05) | Launch-blocker | S | Owner |
| PCI scope | - | **Not applicable today** (no cards). Keep it that way with hosted card pages (§2) | - | - | Decision when cards are added |
| Tax invoices (facture normalisée) | See §2 | **Missing** | **Launch-blocker** | L | Provider + tax adviser |
| Accessibility | WCAG / Apple and Google guidelines | **Partial**: screen-reader labels (`Semantics`) in 26 of 165 Dart files. No audit, and no automated contrast or tap-size checks | First 90 days | M | No |

## 11. Mobile release

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| **iOS build** | - | **Missing**: no `Runner.xcodeproj` in `apps/customer/ios` or `apps/driver/ios`. The iOS job in `.github/workflows/mobile-release.yml` (line 244) skips itself. Flutter has never been compiled in this work (HANDOFF) | **Launch-blocker** | M | Owner: Apple developer account, a Mac |
| Automatic builds to the stores | fastlane / upload to Play and TestFlight | **Partial**: CI builds signed Android APKs/AABs and attaches them to GitHub releases (`mobile-release.yml`, `docs/ops/mobile-release.md`). There is no upload to Play, TestFlight or AppGallery | First 90 days | S | Store accounts |
| Staged rollout | Play staged rollout, App Store phased release | **Missing** (comes with automatic store uploads) | First 90 days | S | - |
| Crash reporting | Standard | **Partial**: the customer app uses Crashlytics (`apps/customer/lib/services/crash_reporting.dart`). **The driver app has none**: `firebase_crashlytics` is not in `apps/driver/pubspec.yaml`, even though CI passes `DRIVER_SENTRY_DSN` | **Launch-blocker** (the driver app runs the operation) | S | No |
| Golden-image screen tests, analyser | Standard | **Partial**: driver goldens exist but must be regenerated. `flutter analyze` and `flutter test` have never been run on this branch | Launch-blocker | S | Mac |

## 12. Localisation

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| French | - | **Exists**: customer (`apps/customer/lib/l10n/strings_fr.dart`), driver (`app_fr.arb`), portals (`apps/*/src/lib/i18n/fr.json`), API (`apps/api/lang/fr.json`) | - | - | No |
| Lingala | - | **Partial**: customer, driver and API files exist. **Not reviewed by a native speaker (QA TL-001)**; the driver app keeps draft strings (`apps/driver/lib/l10n/ln_drafts.json`). Not in the portals | **Launch-blocker** (customer and driver apps) | S | Owner: a translator |
| Kikongo | - | **Partial**: API only (`apps/api/lang/kg.json`) | Later | M | Owner |
| Swahili (east: Goma, Bukavu, Lubumbashi) | - | **Missing** everywhere | First 90 days if launching in the east, otherwise Later | M | Owner: city plan |
| Tshiluba (Kasaï) | - | **Missing** | Later | M | Owner |

## 13. Operations

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| **Drawing delivery zones** (polygons on a map, turned into H3 cells, previewed) | Standard | **Missing**: `Models/DeliveryZone.php` and `DeliveryZoneCell.php` exist, but there is **no API to create or edit zones and no map tool**. Admins can only assign existing zones to a city (`routes/api_catalogue_growth.php` line 107). The HANDOFF says zones must be drawn for real restaurants | **Launch-blocker** | M | No |
| City launch tooling | A checklist (zones, fees, taxes, drivers, restaurants, flags) | **Partial**: cities with currency and time zone (`Admin/CityController.php`), feature switches per city, demand counts (`Application/Cities/CityDemand.php`). No launch checklist | First 90 days | S | No |
| Restaurant onboarding: self-serve | talabat, Uber Eats sign-up pages | **Exists**: public application → approval → setup checklist → go live (`Application/Restaurants/RestaurantOnboarding.php`) | - | - | No |
| **Restaurant KYC and contract** (RCCM, Id.Nat, NIF, owner ID, payout account, contract signed electronically) | Standard | **Missing**: `restaurant_applications` holds only name, contact, city, address and branch count. There are no documents, no contract acceptance and no payout account | **Launch-blocker** (needed for tax invoices and payouts) | M | Owner / lawyer: the contract; maybe an e-signature provider |
| Driver onboarding funnel | Standard | **Exists**: sign-up, KYC, documents with expiry, agreements, payout accounts (`Application/Drivers/DriverSignup.php`, `KycService.php`, `DocumentExpiry.php`, `DriverAgreements.php`). No measurement of where applicants drop out (needs §9 analytics) | - | - | No |
| Live operations map | Standard | **Being built now** (closeout/admin-advanced) | - | - | - |

## 14. Quality and resilience

| Capability | Leaders have | TastyLife status | Priority | Effort | Decision? |
|---|---|---|---|---|---|
| Load tests | Standard | **Partial**: k6 scripts with time targets (`loadtest/browse.js`, `checkout.js`, `driver.js`, `smoke.js`). No result has been recorded at launch-level traffic on the production-sized setup | **Launch-blocker** (run it once and record the result) | S | No |
| Independent penetration test | Standard | **Missing**: no report in `docs/security`. Automated scanning exists (`.github/workflows/security.yml`: CodeQL, Semgrep, Trivy, osv-scanner, gitleaks) | **Launch-blocker** | M (external) | **Owner: the testing company** |
| Backup, point-in-time restore, monthly restore drill | Standard | **Exists**: `deploy/pitr.sh drill` every month with alerts (`docs/ops/disaster-recovery.md`). The off-site bucket and OpenPGP key are still needed from the owner (HANDOFF item 4) | Launch-blocker (owner step) | S | Owner |
| Chaos tests / failover practice (losing the region or Redis, Kafka going down) | Standard | **Partial**: circuit breakers (`Support/Resilience/CircuitBreaker.php`), runbooks (`docs/ops/runbooks.md`, `incident-response.md`). No practice exercise has been run or written down | First 90 days | S | No |
| Encrypted (TLS) relay for calls (TURN over TLS, port 443, for networks that block other traffic) | - | **Missing** (`docs/ops/in-app-calls.md` "Not done yet") | First 90 days | S | No |

---

## Launch-blockers in one list

1. Live mobile-money gateway, with refunds and matching against the provider's settlement file (§2). **Provider G-57.**
2. DGI facture normalisée plus correct receipts (company details, NIF, time zone) (§2, §10). **Provider + tax adviser.**
3. iOS Xcode projects, a first compile, and `flutter analyze` / `flutter test` on both apps (§11).
4. Crash reporting in the driver app (§11).
5. Admin roles with only the access each job needs, and admins limited to their city (§1).
6. A tool to draw delivery zones (§13).
7. Restaurant KYC, contract acceptance and payout accounts (§13).
8. Consent records (marketing / notifications / terms history) before campaigns ship (§10).
9. Declaration to the regulator, hosting location, real company details in the privacy policy (§10). **Owner / lawyer.**
10. Cash limit per driver checked when offering orders (§4).
11. Lingala reviewed by a native speaker (§12).
12. A recorded load-test result, an external penetration test, and the off-site backup key and bucket in place (§14).

---

## Recommended build order: work packages that can run in parallel

**Rules so packages do not edit the same files**

- Each package adds its own `apps/api/routes/api_<wp>.php`, as the existing `api_calls.php` and `api_covers_ads.php` do. The only shared change is one `require` line in `routes/api.php`.
- New code goes in its own folder under `Application/<Module>/`. New migrations get their own timestamps.
- **Files several workers are already changing:**
  - `Domain/Accounts/Permission.php` (admin-advanced and covers-and-ads);
  - `Providers/AppServiceProvider.php`, `api.json`, `lang/*.json`, `apps/admin/src/lib/api.ts` and the admin i18n files;
  - `Http/Api/V1/Resources/CustomerOrderResource.php`;
  - `Application/Customers/OrderPlacement.php` (co-owner);
  - `Application/Dispatch/DispatchService.php` (co-admin);
  - `Application/Support/SupportCases.php`, `Application/Risk/RiskRules.php` (co-after);
  - the whole of `apps/driver/lib` (co-drv2).
- No package below changes those files while the current branches are open. Where a package needs one, the change is listed as a **merge step**, done once by the person merging after the current branches are in.

### Wave A: start now (no conflict with the work in progress)

| WP | Scope | Owns these files / folders | Needs |
|---|---|---|---|
| **A1 Mobile-money gateway** | A real `PaymentGateway` for the chosen aggregator (start, check status, callback signature, refund); matching against the provider's settlement file; a `Disbursement` port for payouts later | `Infrastructure/Payments/<Provider>Gateway.php`, `Infrastructure/Payments/<Provider>Signature.php`, `Application/Settlements/ProviderStatementImport.php`, new migration `provider_statements`, `config/payments.php` provider block, tests | Provider G-57 sandbox. Merge step: bind it in AppServiceProvider |
| **A2 Fiscal invoicing (DGI)** | A `FiscalInvoicer` port with an e-MCF / EIS adapter; fiscal numbering and the DGI authentication code on settlement statements and customer receipts; tables for NIF and legal entity | `Application/Fiscal/*`, `Infrastructure/Fiscal/*`, migration `fiscal_invoices`, `routes/api_fiscal.php`, `docs/ops/fiscal-invoicing.md` | Tax adviser + EIS provider. Merge step: call it from `StatementDocuments.php` (co-owner is changing that file, so do it after co-owner merges) |
| **A3 iOS projects and Flutter green build** (Mac) | Create `Runner.xcodeproj` for both apps, capabilities (push, VoIP, background), widget target; `flutter analyze` / `flutter test` / goldens; turn on the iOS CI job | `apps/*/ios/**`, `.github/workflows/mobile-release.yml` | Mac, Apple account. Coordinate with co-drv2, which changes `apps/driver/ios/Runner/AppDelegate.swift`: do the driver app after co-drv2 merges, the customer app now |
| **A4 Zone drawing tool** | API to create, edit and preview zones (GeoJSON polygon → H3 cells using the existing `RecomputeH3Cells` logic); admin map page | `Application/Zones/*`, `Http/Api/V1/Admin/ZoneController.php`, `routes/api_zones.php`, `apps/admin/src/app/(console)/zones/**`, `apps/admin/src/lib/zones-*.ts` | Google Maps JS key (exists for the apps) |
| **A5 Restaurant KYC, contract and payout account** | Documents (RCCM, Id.Nat, NIF, owner ID), versioned contract acceptance, restaurant payout account (modelled on `DriverPayoutAccount`), admin review; go-live refused until done | `Application/Restaurants/RestaurantKyc.php`, `RestaurantContracts.php`, `RestaurantPayoutAccounts.php`, migrations, `routes/api_restaurant_kyc.php`, `apps/owner/src/app/**/compliance/**`, `apps/admin/src/app/(console)/restaurant-kyc/**` | Lawyer: contract text. Merge step: go-live check in `RestaurantOnboarding.php` (one line) |
| **A6 Consent and privacy** | `consents` table (purpose, version, given / withdrawn, source), API for customers and drivers, export includes consents; the campaign audience must respect it | `Application/Privacy/Consents.php`, migration, `routes/api_privacy.php`, customer settings screen `apps/customer/lib/features/privacy/**` | Lawyer: wording. Merge step: a filter in admin-advanced `CampaignAudience.php` once that branch is in |
| **A7 Quality gates** | Run the k6 load tests on staging at the target and write the results into `loadtest/RESULTS.md`; failover practice notes; TURN over TLS | `loadtest/**`, `deploy/compose*.yml` calls profile, `docs/ops/in-app-calls.md`, `docs/ops/chaos-drills.md` | Staging VPS. Pen test booked by the owner in parallel |
| **A8 Status page and app remote config** | Hosted status page fed by Alertmanager; read-only `GET /system/config` (flags and settings the apps may see) | `deploy/monitoring/alertmanager/*`, `Http/Api/V1/System/ClientConfigController.php`, `routes/api_client_config.php` | Status page provider |

### Wave B: after the current branches merge (they need the files those branches are changing)

| WP | Scope | Owns these files / folders | Why it waits |
|---|---|---|---|
| **B1 Admin roles with limited access** | Roles defined as sets of permissions (Support agent, Finance, Ops dispatcher, City manager, Marketing, Super admin); limiting admins to a city through `staff_cities`; admin UI to assign roles | `Domain/Accounts/AdminRole.php`, `Application/Accounts/AdminRoles.php`, migration, `routes/api_admin_roles.php`, `apps/admin/src/app/(console)/team/**` | Changes `Permission.php` / `Role.php` / `AccountController.php`, which two branches are changing |
| **B2 Driver cash limit and demand heatmap** | Cash limit in `DriverEligibility.php`; heatmap endpoint from `CityDemand`; driver app map layer and a "hand in cash" banner | `Application/Dispatch/CashLimit.php`, `DriverEligibility.php`, `routes/api_driver_ops.php`, `apps/driver/lib/features/heatmap/**` | The driver app is being redesigned (co-drv2), and dispatch code is touched by co-admin |
| **B3 Driver crash reporting and product analytics** | Crashlytics in the driver app; an `Analytics` facade with an event list in both apps (browse → add → checkout → paid; driver sign-up steps) | `apps/*/lib/services/analytics.dart`, `apps/driver/lib/services/crash_reporting.dart`, pubspecs, `docs/events/client-events.md` | Changes `main.dart` / pubspecs that co-drv2 and co-browse are changing. Do the customer part first (co-browse merges soon) |
| **B4 Trust and safety v2** | Promo limits per device and per phone number; velocity rules; Play Integrity / App Attest; message on a new device; mock-location detection | `Application/Risk/*` (new files), `RiskRules.php` | co-after is changing `RiskRules.php` |
| **B5 Wallet, service fee and payout automation** | Customer wallet ledger (refunds as credit); service fee rule; automatic driver and restaurant payouts through A1's disbursement port | `Application/Wallet/*`, `Application/Pricing/ServiceFee.php`, `Application/Settlements/PayoutRuns.php` | Needs A1 and A5; the service fee touches `OrderPlacement.php` (co-owner) |
| **B6 Admin SSO** | OIDC sign-in for admins (keeping 2FA and the VPN as they are) | `Http/Api/V1/Auth/OidcController.php`, `routes/api_sso.php`, admin login page | Owner: identity provider; touches the admin login page that portal-redesign is changing |

### Wave C: First 90 days and later (after launch)

- **C1** Driver shifts / slot booking, plus incentives and quests.
- **C2** Restaurant self-serve sponsored listings, charged on the restaurant's statement. Builds on covers-and-ads.
- **C3** Subscription (TastyLife Plus), with recurring mobile-money billing.
- **C4** Arrival-time model: learn preparation time per restaurant, add a routing provider, compare estimates with actual times.
- **C5** Brand / franchise groups and group reports.
- **C6** Call centre / number masking (G-56), and a chatbot first line.
- **C7** Data warehouse (revisit the decision on line 174 of `decisions.md`), and a public developer portal with sandbox keys.
- **C8** Swahili / Tshiluba / Kikongo, and an accessibility audit.
- **C9** Gift cards, group orders, fleet partners.

Packages A1-A8 can run at the same time; their only shared change is one `require` line each in `routes/api.php`. B1-B6 start as each blocking branch merges. B1 and B3 come first because they are launch-blockers.

---

## Sources (market and law)

- Deliverect order management (order injection, kitchen printing, POS list, Sentinel monitoring, dispatch): https://deliverect.com/en/order-management
- talabat pro benefits: https://www.khaleejtimes.com/kt-network/talabat-pro-delivers-more-than-ever-bigger-savings-exclusive-perks-and-unmatched-convenience
- HungerStation Plus 10 million+ subscribers: https://en.sharikatmubasher.com/media-hub/news/21489246/hungerstation-plus-surpasses-10mn-subscribers-100mn-orders?lang=en
- Uber Eats sponsored listings (pay per click, self-serve targeting): https://www.restaurantdive.com/news/uber-eats-unveils-first-ad-format-with-sponsored-restaurant-listings/584422/
- Glovo Couriers app (zone insights, challenges, schedule): https://apps.apple.com/gb/app/glovo-couriers/id1451416371
- DRC facture normalisée (DEF, e-MCF / EIS, enforced from 2026, penalties): https://edicomgroup.com/blog/electronic-declaration-standardized-invoice-democratic-republic-of-congo
- DRC data protection (Digital Code 23-010, consent, declaration, transfers, APD / ARPTIC): https://www.dlapiperdataprotection.com/?c=CD&t=law
