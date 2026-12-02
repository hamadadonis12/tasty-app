# Customer acceptance screenshots

Captured from the shipped iOS app on a simulator, driven by
`integration_test/customer_journey_test.dart` and
`integration_test/customer_delivery_test.dart` through
`flutter drive`, against the real seeded PostgreSQL backend on
`http://127.0.0.1:8000/api/v1`.

These are the real app surface. None of them is a widget-test render or a
gallery screen, and each one is a photograph of the screen it is named for -
the test pushes that screen before taking the shot, because a screenshot taken
after merely changing some state is a picture of the previous screen with a
new name.

| File | Shows |
| --- | --- |
| `01-guest-home.png` | Home on first launch, as a guest, with no account |
| `02-location-selection.png` | "Where are we delivering?", before any location is chosen |
| `03-serviceable-restaurants.png` | The restaurants the backend says reach that point |
| `04-restaurant-menu.png` | A branch menu loaded from the backend |
| `05-cart.png` | The cart, built as a guest |
| `06-auth-gate.png` | The sign-in sheet a guest meets at checkout |
| `07-registration-address.png` | The saved delivery address |
| `08-validated-checkout.png` | Checkout, after the server priced the cart |
| `10-tracking-before-assignment.png` | Tracking before the driver has moved |
| `11-tracking-with-driver.png` | Tracking with the real backend driver and position |
| `12-handover-code.png` | The server-issued handover code |
| `13-delivered.png` | Delivered, with the driver and code gone and the receipt kept |
| `14-order-history.png` | Order history, from the backend |
| `15-receipt.png` | The server's receipt snapshot |
| `16-loyalty.png` | Points, awarded by the server on delivery |

## What the map shows

Every tracking screenshot shows **"Map unavailable in this build"**. These were
taken from a keyless build, which is the honest fallback rather than a failure:
no Google Maps key has been used, and the map must not be called verified until
it has rendered Google's tiles on a device with a valid, restricted key. See
`docs/demo/google-maps-setup.md`.

## About the code in `12-handover-code.png`

Those digits came from a throwaway local database that is reseeded between
runs, and they were rotated and consumed during the same run - the driver
verified a later code, and the delivery completed. They open nothing.

They are shown because the handover code is one of the things this pass had to
evidence. In ordinary use a handover code should not be screenshotted: it is a
credential, and a screenshot is a copy of it that outlives the delivery.

## Retaking them

```bash
# a clean backend
cd apps/api
php artisan migrate:fresh --force && php artisan db:seed --class=DemoSeeder --force
php -d ffi.enable=1 -S 127.0.0.1:8000 -t public public/index.php

# a clean device (the session lives in the Keychain and survives a rerun)
xcrun simctl uninstall <device-id> com.hagobsarkissian.tastylife

cd apps/customer
flutter drive --driver=test_driver/integration_test.dart \
  --target=integration_test/customer_journey_test.dart -d <device-id> \
  --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1 \
  --dart-define=CUSTOMER_SHOW_SIMULATED_OTP=true

flutter drive --driver=test_driver/integration_test.dart \
  --target=integration_test/customer_delivery_test.dart -d <device-id> \
  --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1
```

`ffi.enable=1` on the server is not optional: the usual `preload` setting
permits FFI from the command line and blocks it under every web SAPI, so H3
fails for served requests while `php artisan dispatch:check` run from a
terminal looks fine. The check reports this; `apps/api/docs` explains it.
