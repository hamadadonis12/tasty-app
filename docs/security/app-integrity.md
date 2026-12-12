# Trust and safety v2: app integrity, velocity rules, blocks, promotion limits

Enterprise gaps package B4. This page says what the server does, how to switch
each part on, and what the native (Android and iOS) code must do. The native
parts are not in the repository yet: the Flutter side is ready and sends
nothing until they exist.

## What is checked, and where

| Moment | Route | Checks |
|---|---|---|
| Asking for a sign-in code | `POST customer/auth/login/request`, `POST driver/password/forgot` | Blocks, code-request velocity |
| Starting a sign-up | `POST customer/auth/signup` | Blocks, sign-up and code-request velocity |
| Typing the code | `POST customer/auth/login/verify`, `POST customer/auth/signup/verify` | Blocks, app integrity (only "block" applies here) |
| Placing an order | `POST customer/orders` | Blocks, order / cancellation / failed-payment velocity, app integrity |
| Pricing a cart, placing an order | `cart/validate`, `orders` | Promotion limits per phone and number (codes) |
| Entering a referral code | `POST customer/referral` | Promotion limits, and no code from the phone of the account that shared it |
| Starting a mobile-money payment | `POST customer/orders/{order}/payments` | Promotion limit per mobile-money number |

The checks live in `App\Http\Middleware\RiskCheckpoint` and
`App\Application\Risk\*`. Every decision other than a plain pass is written to
`risk_decisions`; a hold or a block also raises a flag on the risk page.

The apps send their install id and system with every request
(`X-Install-Id`, `X-Platform`). Network addresses and phone numbers are only
stored as keyed fingerprints (`BlindIndex`), never in the clear.

### Actions

- **allow**: let it through and write it down (watch only).
- **step_up**: checkout answers `STEP_UP_REQUIRED` (403). The app asks for a
  code (`POST customer/step-up/request`), the customer types it
  (`POST customer/step-up/verify`) and the retried order carries the pass in
  `X-Step-Up-Token`. One pass, one order, ten minutes.
- **hold**: the order is taken but kept from drivers until someone on the
  risk page clears the flag or releases the order.
- **block**: refused with `RISK_BLOCKED` (403).

Before an account exists (sign-up, code requests, sign-in) only allow and
block apply. The address rules start switched off or watch-only, because
many people in Kinshasa share one public address on mobile data.

All thresholds are in `config/risk.php` and are changed on the admin
console's Risk page (stored in `platform_settings`, every change audited).
`risk:prune` (daily) removes counts older than 95 days.

## Turning on app integrity

Off until keys are set; without them the apps are told "not wanted".

### Android: Play Integrity

1. In Google Cloud, enable the Play Integrity API for the project linked to
   the app in the Play Console, and create a service account allowed to
   call it. Download its JSON key.
2. Set `PLAY_INTEGRITY_SERVICE_ACCOUNT` to the JSON text or a path to the
   file. Package names default to `com.tastylife.customer` /
   `com.tastylife.driver` (`PLAY_INTEGRITY_*_PACKAGE`).
3. `PLAY_INTEGRITY_DEVICE_VERDICT` (default `MEETS_DEVICE_INTEGRITY`) and
   `PLAY_INTEGRITY_REQUIRE_PLAY_RECOGNIZED` (default true) say what passes.

The server decodes each token with Google (`decodeIntegrityToken`) and checks
the package, our one-time challenge, the time, the app verdict and the device
verdict. Google being down counts as no check, not a failed one.

### iPhone: App Attest (and DeviceCheck)

1. `APPLE_TEAM_ID`, and the bundle ids if they differ from the defaults
   (`APPLE_CUSTOMER_BUNDLE_ID`, `APPLE_DRIVER_BUNDLE_ID`).
2. App Attest: download **Apple App Attestation Root CA** from
   Apple PKI (https://www.apple.com/certificateauthority/) and set
   `APPLE_APP_ATTEST_ROOT_CA` to its path, then `APPLE_APP_ATTEST_ENABLED=true`.
   `APPLE_APP_ATTEST_ENVIRONMENT=development` also accepts Xcode builds. The
   certificate is not in the repository (it could not be downloaded from
   this build machine); check its fingerprint against Apple's page.
3. DeviceCheck (older phones): a DeviceCheck key from the Apple developer
   account, `APPLE_DEVICECHECK_KEY_ID` and `APPLE_DEVICECHECK_PRIVATE_KEY`
   (the .p8 text or a path).

App Attest is checked entirely on the server: the certificate chain up to
Apple's root, the challenge in the certificate, the key id, the team and
bundle id, then each assertion's signature and rising counter.

Then choose on the Risk page what a failed check and a missing check do. Start
with "hold" for failed and "allow" for missing, and watch "What the rules did"
before going stricter: old app versions send no check at all.

## The flow the apps follow

1. `POST /integrity/challenge` `{install_id, app, platform}` →
   `{wanted, methods, challenge, expires_at}`. Stop if `wanted` is false.
2. Android: Play Integrity token with `nonce = challenge`, then
   `POST /integrity/verify` `{install_id, app, platform: "android", method: "play_integrity", challenge, token}`.
3. iPhone, first time on this install: generate an App Attest key, attest it
   with `clientDataHash = SHA-256(challenge as UTF-8)`, send
   `POST /integrity/attest` `{install_id, app, key_id, challenge, attestation (base64)}`,
   keep the key id when `passed` is true, and ask for a new challenge.
4. iPhone, each check: assertion with `clientDataHash = SHA-256(challenge)`,
   `POST /integrity/verify` `{..., platform: "ios", method: "app_attest", challenge, key_id, assertion (base64)}`.
   If `reasons` contains `unknown_key`, forget the key (made again next time).
5. iPhone without App Attest: `DCDevice` token,
   `POST /integrity/verify` `{..., method: "device_check", challenge, token}`.

The customer app does this in `lib/services/trust_safety.dart` before a sign-in
code is checked and before checkout. It never holds the customer up: any
failure is ignored and the server's "missing" rule decides.

## Native code still to write (for the Mac developer)

The Flutter side talks to the method channel **`tastylife/app_integrity`**
(`AppIntegrityBridge` in the customer app). Every method may return `null` /
`false`; nothing more is needed for the app to keep working.

| Method | Arguments | Returns |
|---|---|---|
| `playIntegrityToken` (Android) | `nonce` | the integrity token |
| `appAttestSupported` (iOS) | - | `DCAppAttestService.shared.isSupported` |
| `storedAppAttestKey` / `storeAppAttestKey` / `forgetAppAttestKey` (iOS) | `keyId` for store | the key id kept in the Keychain (this device only) |
| `generateAppAttestKey` (iOS) | - | `generateKey` result |
| `attestAppAttestKey` (iOS) | `keyId`, `challenge` | `attestKey(keyId, clientDataHash: SHA256(challenge))`, base64 |
| `assertAppAttestKey` (iOS) | `keyId`, `challenge` | `generateAssertion(keyId, clientDataHash: SHA256(challenge))`, base64 |
| `deviceCheckToken` (iOS) | - | `DCDevice.current.generateToken()`, base64 |

### Android (Kotlin, `MainActivity`)

Add `implementation("com.google.android.play:integrity:1.4.0")` to
`apps/customer/android/app/build.gradle.kts`, then:

```kotlin
MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "tastylife/app_integrity")
    .setMethodCallHandler { call, result ->
        if (call.method != "playIntegrityToken") return@setMethodCallHandler result.notImplemented()
        val nonce = call.argument<String>("nonce") ?: return@setMethodCallHandler result.success(null)
        IntegrityManagerFactory.create(applicationContext)
            .requestIntegrityToken(IntegrityTokenRequest.builder().setNonce(nonce).build())
            .addOnSuccessListener { result.success(it.token()) }
            .addOnFailureListener { result.success(null) }
    }
```

The challenge is already base64url without padding, as Play requires.
Phones without Google Play (Huawei) answer nothing; their platform is sent as
`huawei`, which the server never checks.

### iOS (Swift, `AppDelegate`)

Add the **App Attest** capability (entitlement
`com.apple.developer.devicecheck.appattest-environment`: `production` for
release builds). Then, with `import DeviceCheck` and `import CryptoKit`:

```swift
let channel = FlutterMethodChannel(name: "tastylife/app_integrity", binaryMessenger: controller.binaryMessenger)
channel.setMethodCallHandler { call, result in
    let args = call.arguments as? [String: Any] ?? [:]
    let hash = { (c: String) in Data(SHA256.hash(data: Data(c.utf8))) }
    switch call.method {
    case "appAttestSupported": result(DCAppAttestService.shared.isSupported)
    case "generateAppAttestKey":
        DCAppAttestService.shared.generateKey { id, _ in result(id) }
    case "attestAppAttestKey":
        DCAppAttestService.shared.attestKey(args["keyId"] as! String, clientDataHash: hash(args["challenge"] as! String)) { data, _ in
            result(data?.base64EncodedString()) }
    case "assertAppAttestKey":
        DCAppAttestService.shared.generateAssertion(args["keyId"] as! String, clientDataHash: hash(args["challenge"] as! String)) { data, _ in
            result(data?.base64EncodedString()) }
    case "deviceCheckToken":
        DCDevice.current.generateToken { data, _ in result(data?.base64EncodedString()) }
    // storedAppAttestKey / storeAppAttestKey / forgetAppAttestKey: one Keychain
    // item, kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly, so a backup
    // restored on another phone does not bring the key.
    default: result(FlutterMethodNotImplemented)
    }
}
```

Call `result` on the main thread. Test on a real iPhone: the Simulator does
not support App Attest.

The driver app does not send integrity checks yet; the same channel and
service can be added to it later. It already sends `is_mocked` (Android) /
`is_simulated` (iOS 15+, geolocator's `isMocked`) with each position.

## Signed-in devices and the new-device notice

- `GET customer/sessions`, `DELETE customer/sessions/{id}`,
  `POST customer/sessions/sign-out-others` (the same under `driver/`).
- The first sign-in from a phone the account has never used, when it has
  used another, sends a push and an inbox message ("New sign-in to your
  account"), type `account.new_device`. The customer app opens Signed-in
  devices from it.
