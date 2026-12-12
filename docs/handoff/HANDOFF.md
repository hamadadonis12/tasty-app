# Handoff: where the work stopped (12 Dec 2026)

Read this first if you are continuing in Cursor or on the MacBook.

## Where the code is
- Repository: `hagsak/Tastylife-Mobile-app-and-portals-`, branch `main`.
- The cloud session's `release/tracker-close-out` (up to `42e3fb58`) is merged into `main`: see "Close-out merged into main" below for what was combined and what was decided.
- To bring it into Adonis's repo: push `main` there and open a PR against `hagob-code`.

## Done and in the branch
- Tracker close-out:
  - live updates;
  - security and encryption;
  - admin VPN and allowed addresses;
  - point-in-time restore;
  - module events;
  - driver terms and payout accounts.
  The PR description has the full list.
- iPhone Dynamic Island, Live Activity and widgets, and the Android widget: code only, needs the Mac (`docs/ops/ios-live-activity.md`).
- Driver app map-first design with Google Maps (`apps/driver/docs/map-first.md`).
- Customer app:
  - the 8 urgent fixes;
  - HungerStation-style order card;
  - up to 3 orders at once;
  - checkout totals and map;
  - restaurant page fix.
- QA report (`TastyLife_QA_Bug_Report.xlsx`): fixed, with these left over:
  - **TL-001:** Lingala needs a native speaker.
  - **TL-005:** dietary preferences are not yet used in Find My Craving.
  - **TL-028:** dark mode is still off in the tab bar labels, the checkout Edit chip and the dish photo boxes.
  - **TL-038:** Profile › Saved addresses should open as a list first, and the account's default address should be used after signing in at checkout.
  - **TL-041:**
    - a Reorder button on the receipt;
    - business details and the time zone on the receipt;
    - hide "My order is late" on a cancelled order.
  - **TL-051:** the chosen options don't show in the checkout summary.
  - **TL-053:** Android Back on Profile, and a "+" on the dish cards of the restaurant page.
  - **TL-055:** no notification when an order is placed.
  - **TL-057:**
    - "basket"/"cart" wording in `checkout_issues.dart` and `checkout_controller.dart`;
    - Settings header overlap;
    - the greeting name is not capitalised.

## In-app calls (done, needs the Mac)
- **What it is:** driver ↔ customer calls inside the app, like Keeta, merged into this branch. It uses WebRTC, a self-hosted coturn relay (the `calls` profile, off by default), CallKit and PushKit on iPhone, and a full-screen incoming call on Android. The shared code is in `packages/tastylife_calls`.
- **Status:** server, push service, admin call log and deploy are tested. The Flutter code has not been compiled yet.
- **Mac steps:** in `docs/ops/in-app-calls.md`.
  - Run `flutter pub get` in `packages/tastylife_calls` and both apps, then commit the lock files.
  - Turn on the Xcode capabilities: Push Notifications, and Background Modes with Voice over IP, Audio and Remote notifications.
  - Test on two real phones.
- **Known gaps:**
  - TURN over TLS is off until `TURN_TLS_PORT` is set (see
    docs/ops/in-app-calls.md);
  - check the `isAccepted` field of `flutter_callkit_incoming`.

## HungerStation experience (built, December 2026)
The plan is in `docs/handoff/hungerstation-experience-plan.md`. Built in the customer app and the API:
- **Browse and menu:** one Home list (open first, closed at the bottom), the address sheet from the header, a time window and delivery fee on each row, filter chips, add from the row, the bag bar, the options as a sheet, menu search and a Popular section.
- **Bag and checkout:** the bag checks itself, Undo on remove, a closed-restaurant card, "You may also like", remembered payment and tip, the time as a window, a price re-checked before it expires, the mobile-money countdown and Send again, reorder with notes, and a note for the kitchen on each dish.
- **After ordering:** tracking with the map on top, the timeline with times, late wording, Help from tracking and the receipt, problem reports, My cases, the delivered screen, the rating prompt, points and the tier bar, and the Orders tab.
- **API:** fees and pictures per restaurant row, `status_history`, `popular_item_ids`, the "Order placed" push (TL-055) and "Your driver is close" (`order.driver_nearby`, once per delivery within 500 m).
- **Rewards and codes (S5, A2):** goodwill points carry a reason support chooses (`late_order`, `missing_item`, `wrong_item`, `quality`, `other`) and read as "Late order credit" and so on; older gifts keep "A gift from TastyLife". "My codes" in Rewards lists the codes the customer can use now (`GET /customer/discount-codes`, checked by checkout's own rule); tapping one puts it into checkout, or keeps it for the next checkout when the bag is empty. A code is shown to customers only when staff tick "Show to customers in the app" (`discount_codes.advertised`), or when it was given to that one customer (`customer_id`, never advertised).
- **Call-back after a fresh start:** the order and its tracking carry `calls_allowed_until`, so the call-back row also shows when tracking is opened after delivery.

- **Offers and reviews (F4, R6):** each restaurant row and the menu carry `offers[]` (label, kind, every condition), built from the live discount codes tied to the restaurant that staff marked "Show to customers in the app"; the conditions open in a sheet. `GET /customer/restaurants/{id}/ratings` gives the average, the count and the newest comments signed "Amani K."; the Reviews tab shows from 5 ratings.
- **Problem reports and cases (S2):** up to 3 photos on a report (re-encoded without metadata, stored encrypted, deleted 90 days after the report closes by `disputes:prune-photos`), a case reference and a reply-by time on the confirmation and in the admin console (with an "overdue" badge), and a `support.case_changed` push (replacing `support.replied`) that opens My cases.
- **Late cancel-and-refund (S4):** 20 minutes past the end of the arrival window (or 60 minutes after the restaurant got it, with no window), and before pickup, the customer can cancel an accepted order with a full refund (`late_order`); tracking shows a "Your order is late" card. Settings: `ORDER_LATE_CANCEL_*`.

Everything in the plan is built. Left out on purpose: photos and the case reference in My cases rows, and the late cancel in the Help sheet.


## Added on 12 Dec 2026 (second round)
All in this branch, merged and checked together: 1,982 API tests passed (after the third round), 5 skipped for Kafka; phpstan 0 errors; owner and admin portals tested and built; push service and deploy tests passed.

- **Firebase:**
  - staging and production projects, settings for both apps in `apps/firebase/`;
  - `scripts/mobile/firebase-config.sh`;
  - `docs/ops/firebase.md`.
- **iPhone Live Activity v2:**
  - HungerStation layout: logo plus arrival time in the Dynamic Island; driver, car and plate on the card;
  - one setting for the bundle and App Group in `apps/customer/ios/Flutter/AppGroup.xcconfig` (bundle `com.hagobsarkissian.tastylife`);
  - `APNS_CUSTOMER_BUNDLE_ID`.
- **Driver app redesign v2:**
  - real map, or a "Map unavailable" card;
  - location explainer, slide to go online, swipe to accept;
  - earnings chart and documents.
- **Customer app:**
  - quick add, address sheet, Offers, "Your usual", placeholders and cached lists;
  - cover photos and banners;
  - live tracking map and timeline;
  - Help with photos and automatic credit;
  - rating with tip;
  - driver–customer chat;
  - consent prompts;
  - remote config screens.
- **Restaurant portal:**
  - new look and live kitchen board;
  - offers, reports, reviews, bulk menu table, kitchen tickets;
  - Deliverect-style hours (per channel, special days), busy/pause, auto-accept;
  - several menus with per-branch prices;
  - compliance (papers, contract, payout account);
  - POS Integrations page.
- **Admin console:**
  - new look;
  - banners (ads), zones on a map, app settings, status page;
  - restaurant papers queue;
  - POS integrations;
  - order chat view;
  - help rules.
- **POS integration:**
  - `docs/integrations/pos-api.md`, the Postman kit in `docs/integrations/postman/`;
  - `pos:sandbox-issue`;
  - needs `PARTNER_WEBHOOKS_ENABLED=true`.
- **Crash reports and analytics** (consent-based): `docs/events/client-events.md`.

## Close-out merged into main (12 Dec 2026)
`main` (HungerStation rounds 1-3, already on staging and TestFlight) and `release/tracker-close-out` built some of the same things twice. Where they overlapped, main's contract won, because the released apps depend on it; close-out's own features were kept.

- **Offers:** one source, `Promotions\RestaurantOffers`, worked out live on every request, for the restaurant rows, the menu header and the Deals list (`GET /customer/restaurants/offers`). Only advertised codes tied to the restaurant are shown; a code for every restaurant is not one restaurant's offer. `kind` is `percent_off` or `amount_off`. Each offer carries main's `label` and `conditions` plus close-out's figures (`id`, `code`, `percent_bps`, `amount_minor`, `currency`, `min_subtotal_minor`, `max_discount_minor`, `first_order_only`, `ends_at`, `saving_bps`). Order: codes anyone may use first, then the biggest saving on a typical bag (`ORDER_OFFERS_REFERENCE_BASKET_CENTIMES`). Close-out's cached `StorefrontOffers` / `StorefrontOfferList` were removed.
- **Restaurant rows:** close-out's cover and logo sizes (`RestaurantImages`), still https links or null (`RestaurantImages::httpsLink`); `free_delivery`, `minimum_order_centimes` and `small_order_fee_centimes` next to main's fee fields.
- **Problem-report photos:** main's tables, routes and storage (`support.dispute_photos`, signed customer links, the audited admin route), with close-out's photos-at-report-time, item lines and automatic resolution added. Close-out's migration only adds `width` and `height`. The customer hears about a case once: main's `support.case_changed` push (close-out's second `dispute.updated` push was dropped).
- **Calls:** main's TURN over TLS on 5349 with Caddy's certificate (`docs/ops/in-app-calls.md`).
- **Migrations:** checked on a database at main's schema: the 25 new ones apply, roll back and re-apply, and the result matches a fresh install.
- **Cover uploads:** `imagescale` with bicubic returns false on some GD builds (system libgd 2.3); it now falls back to the default filter instead of saving a cover with no sizes.
- **Staging:** close-out changed `deploy/Caddyfile` (admin map tiles in the portal CSP, the status page). The staging shared-host Caddyfile on the server is not in git and is updated by hand to match.

## Mac developer, in this order
1. `scripts/mobile/firebase-config.sh staging`.
2. In `apps/customer` and `apps/driver`:
   - `flutter pub get`, `pod install`;
   - `flutter analyze`, `flutter test`;
   - commit the lock files.
   New packages: `flutter_webrtc`, `flutter_callkit_incoming`, `firebase_analytics`, `firebase_crashlytics`, `google_maps_flutter` (driver).
3. Driver goldens: `flutter test test/driver_screens_test.dart --update-goldens`.
4. Xcode:
   - widget extension and App Group `group.com.hagobsarkissian.tastylife` (`docs/ops/ios-live-activity.md`);
   - VoIP and push capabilities (`docs/ops/in-app-calls.md`);
   - add `GoogleService-Info.plist` to Runner.
5. Apple `.p8` key into both Firebase projects and onto the server (`APNS_*`).

## Still to build
- **Wave B left:** B5 wallet and payout automation (needs the payment provider), B6 admin SSO.
- **City filter missing:** finance overview, analytics and downloads have no city filter yet (city-limited admins are refused them).
- **Owner portal:** doesn't send `preparation_minutes` on accept yet (the API supports it).
- **Not yet available:** per-branch prices for extras and combos; POS pause per extra.
- **Road routes on maps:** need a routing provider.

## Checks to run before pushing
- **API** (`apps/api`):
  - `php vendor/bin/pint --test`
  - `vendor/bin/phpstan analyse` (the config needs `parseModelCastsMethod: true`, already in `phpstan.neon`)
  - `vendor/bin/phpunit`: last full run (12 December 2026) was 1,709 passed and 5 skipped for Kafka; on a Mac without the demo seed and CREATEROLE, the 2 demo tests in AdminEndpointTest, DemoWalkthroughTest and the 3 in AppDatabaseRoleTest fail locally only.
- **API document:** after any API change run `php artisan scramble:export` with `APP_URL=http://localhost:8000`, then `pnpm --filter @tastylife/types generate`.
- **Portals:** `pnpm typecheck && pnpm lint && pnpm test && pnpm build` in `apps/owner` and `apps/admin`.
- **Flutter** (never compiled in this work, so first priority on the Mac): `flutter pub get`, `flutter analyze` and `flutter test` in `apps/customer` and `apps/driver`. Then regenerate the driver goldens with `flutter test test/driver_screens_test.dart --update-goldens`.
- **Deploy:** `deploy/tests/*.sh`.

## Needed from the owner / Mac developer
1. On the Mac (both apps now build, test and upload to TestFlight, with the widget extension):
   - Apple push key (`APNS_*`) and a VoIP push key for calls;
   - Google Maps keys;
   - Firebase files (`google-services.json`, `GoogleService-Info.plist`);
   - the Android release keystore.
   See `docs/ops/mobile-release.md`.
2. Company details for the privacy policy, in `apps/customer/lib/config/company_details.dart` (RM-05).
3. Draw delivery zones for real restaurants (staging is re-seeded).
4. The off-site bucket and OpenPGP key for point-in-time restore. Turn on the VPN and add admin devices.
5. Choose providers: mobile money (G-57), and number masking and routing (G-56).
