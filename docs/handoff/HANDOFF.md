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
