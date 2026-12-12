# Handoff: where the work stopped (11 Dec 2026)

Read this first if you are continuing in Cursor or on the MacBook.

## Where the code is
- Repository: `hagsak/Tastylife-Mobile-app-and-portals-`
- Branch: `release/tracker-close-out`. Pull request **#62** against `hagob-code` (an exact copy of Adonis's `hagob-code` at `97d90931`). Not merged.
- To bring it into Adonis's repo: push this branch there and open a PR against `hagob-code`.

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
  - no TURN over TLS;
  - the customer's call button hides after delivery;
  - check the `isAccepted` field of `flutter_callkit_incoming`.

## Next work: HungerStation experience (not started)
The plan is in `docs/handoff/hungerstation-experience-plan.md`: 12 journeys, each with the exact change. It splits into three packages that don't edit the same files:
1. **Browse and menu:**
   - a simple dish goes into the bag in 2 taps, with no full page when the dish has no options;
   - the delivery fee shows on restaurant rows.
2. **Bag, checkout and reorder:**
   - a quick address sheet instead of a full page;
   - Reorder fills the bag (receipts now carry the menu item ids).
3. **After ordering:**
   - a tracking timeline with the time of each step;
   - a Help button in tracking that uses the existing complaints API (missing item, wrong item, late, never arrived, overcharged);
   - rating and tip after delivery.

API additions needed before these: the delivery fee per restaurant in the list, and the time of each order step in the order response.


## Added on 12 Dec 2026 (second round)
All in this branch, merged and checked together: 1,848 API tests passed, 5 skipped for Kafka; phpstan 0 errors; owner and admin portals tested and built; push service and deploy tests passed.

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
- Admin console marketing, live map, support chat, vouchers and finance (`closeout/admin-advanced`): merge when pushed.
- Trust and safety v2 (`closeout/trust-safety`): merge when pushed.
- **Wave B left** (`/home/claude/work/enterprise-gaps.md` copy in `docs/handoff/enterprise-gaps.md`):
  - B1 limited admin roles;
  - B2 driver cash limit and heat map;
  - B5 wallet and payouts (needs the payment provider);
  - B6 admin SSO.
- **Server fields the driver app shows when sent:** online time, acceptance rate, rating, photo, next payout (`apps/driver/docs/map-first.md`).

## Checks to run before pushing
- **API** (`apps/api`):
  - `php vendor/bin/pint --test`
  - `vendor/bin/phpstan analyse` (the config needs `parseModelCastsMethod: true`, already in `phpstan.neon`)
  - `vendor/bin/phpunit`: last full run was 1,650 passed and 5 skipped for Kafka.
- **API document:** after any API change run `php artisan scramble:export` with `APP_URL=http://localhost:8000`, then `pnpm --filter @tastylife/types generate`.
- **Portals:** `pnpm typecheck && pnpm lint && pnpm test && pnpm build` in `apps/owner` and `apps/admin`.
- **Flutter** (never compiled in this work, so first priority on the Mac): `flutter pub get`, `flutter analyze` and `flutter test` in `apps/customer` and `apps/driver`. Then regenerate the driver goldens with `flutter test test/driver_screens_test.dart --update-goldens`.
- **Deploy:** `deploy/tests/*.sh`.

## Needed from the owner / Mac developer
1. On the Mac:
   - build and test both apps;
   - set up the iPhone widget extension;
   - Apple push key (`APNS_*`) and a VoIP push key for calls;
   - Google Maps keys;
   - Firebase files (`google-services.json`, `GoogleService-Info.plist`);
   - the Android release keystore.
   See `docs/ops/mobile-release.md`.
2. Company details for the privacy policy, in `apps/customer/lib/config/company_details.dart` (RM-05).
3. Re-seed staging so categories show restaurants. Draw delivery zones for real restaurants.
4. The off-site bucket and OpenPGP key for point-in-time restore. Turn on the VPN and add admin devices.
5. Choose providers: mobile money (G-57), and number masking and routing (G-56).
