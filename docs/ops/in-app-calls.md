# In-app calls between customer and driver

The driver can call the customer, and the customer can call the driver,
**inside the apps, over the internet**, like Keeta. No phone number is ever
exchanged or shown, nothing is paid to a telephone company, and everything
runs on our own servers.

This page explains how it works, what the operator sets up on the server,
what the developer with the Mac must do before the apps can ship it, and how
to test it.

## What people see

| Who | Where | What happens |
| --- | --- | --- |
| Driver | Delivery sheet, **Call** (once the food is collected) | Calls the customer in the app. If the call cannot be made (no answer, poor signal, calls switched off), the end screen offers **Call by phone instead** when the delivery has a number. Calling the restaurant stays a phone call. |
| Customer | Tracking screen, the phone button beside the driver's first name | Calls the driver in the app. |
| Either | Incoming call | Rings like a phone call, also on the lock screen and with the app closed: CallKit on iPhone, a full-screen incoming call on Android. |
| Either | In the call | First name, a timer, **Mute**, **Speaker**, **End**. "Calling…", "Connecting…", "Reconnecting…", "Poor connection: the sound may cut out.", and why a call ended (declined, no answer, missed, could not connect, microphone not allowed, or the server's reason when it refused). |
| Support | Console, order page, **In-app calls** | Who called whom, when, the outcome and the length. Nothing to listen to. |

Texts are in French and English; the driver app's Lingala falls back to
French where there is no Lingala yet. The system call screen (Answer,
Decline, Missed call) follows the phone's language: French unless the phone
is in English.

## The rules (all decided by the server)

- Only the **order's customer** and the **driver carrying it** can call each
  other. A driver the order was taken away from cannot. Anyone else gets
  "not found".
- Only while the delivery is under way (driver assigned, until handover), and
  up to **30 minutes after** it was delivered or cancelled
  (`CALLS_WINDOW_MINUTES_AFTER`). Later: refused with "Calls are possible
  during the delivery and up to 30 minutes after it."
- **One call at a time** per delivery and per person ("One of you is already
  in a call").
- A call rings for **45 seconds** (`CALLS_RING_SECONDS`), then counts as
  missed. A call still open after **60 minutes** (`CALLS_MAX_MINUTES`) is
  closed by the server (a phone that crashed never says it hung up).
  `calls:expire` runs every minute for both.
- Limits: 4 calls started a minute and 30 an hour per person
  (`calls-start`); 150 call requests a minute per person while connecting
  (`calls-signal`).
- Switch: the feature flag **in-app-calls** (console > Features, or
  `FEATURE_IN_APP_CALLS_PERCENT`). Off stops new calls; calls under way finish.

## Privacy

- No phone number: the apps call each other by the call's id; the system call
  screen shows a first name and, where a number would be, the order
  reference.
- First names only, on both sides and in the push that rings the phone.
- **No sound is recorded or stored**, anywhere. The sound goes phone to phone,
  encrypted by WebRTC itself (DTLS-SRTP). When it passes through our relay
  (below), the relay only forwards the encrypted packets; it cannot listen.
- What is kept (`call_sessions`): the delivery and order, who called
  (customer or driver), the two accounts, when it rang, was answered and
  ended, who ended it and why, and the length. Every step is on the audit
  trail: `call.started`, `call.answered`, then one of `call.ended`,
  `call.declined`, `call.missed`, `call.cancelled`, `call.failed`.
- The technical messages that connect the two phones (`call_signals`) contain
  the phones' network addresses. They are deleted the moment the call ends,
  and `calls:expire` deletes anything older than two hours.
- The relay's passwords are made per call from a shared secret and expire
  (90 minutes by default); the username in them is an opaque tag, not the
  account.

## How it works

```
 Driver app                     TastyLife API                   Customer app
 ----------                     -------------                   ------------
 POST /driver/delivery/{d}/calls ->  call "ringing"
                                     push "call.incoming"  ---->  rings (CallKit / full screen)
                                     socket "call.ringing" --->  (app open: in-app screen)
                                <-  POST /calls/{c}/accept  ----  Answer
 reads GET /calls/{c}/signals:
   "active" -> microphone, offer
 POST /calls/{c}/signals (offer, candidates) ->        <- GET /calls/{c}/signals (offer)
                                <-  POST /calls/{c}/signals (answer, candidates)
 ================ sound: phone to phone, or through coturn ================
 POST /calls/{c}/end  ----------->  "ended", length kept; signals deleted
                                     socket "call.ended" ------>  end screen
```

**Signalling through the API, not over the socket.** The phones must swap a
few small messages (a WebRTC offer and answer, and network "candidates")
before the sound can flow. They go through `POST/GET /calls/{call}/signals`:
every message passes the same who-may-call check, size limit (12,000
characters, 300 per call) and rate limit as everything else, and it works
when a phone's live-update socket is down. The socket (Reverb) only nudges
the other phone that something is waiting (`call.ringing`,
`call.accepted`, `call.ended` on the feed; `call.signal` on the socket
only). Relaying the messages between the apps over the socket would have
needed a channel both phones may join and would have put them beyond those
checks; reading once a second for the few seconds of connecting costs little.

**STUN and TURN (coturn).** Two phones on mobile data usually cannot reach
each other directly (carrier NAT). Our coturn server tells each phone its
public address (STUN) and, when needed, forwards the encrypted sound between
them (TURN). The API hands each phone the relay's address with a username
and password that expire (`connection` in the call answers).

**Waking a closed app.**

| Phone | How it rings with the app closed |
| --- | --- |
| iPhone with PushKit set up | Apple VoIP push (`apns_voip`, from the push service) -> `AppDelegate.swift` reports the call to CallKit at once -> the system incoming call screen. |
| iPhone without PushKit | A time-sensitive notification "Incoming call - Patrick is calling you about order TL-1042"; tapping it opens the app on the call while it still rings. |
| Android (Google services) | High-priority Firebase data message -> the app's background handler shows the full-screen incoming call (flutter_callkit_incoming). |
| Huawei without Google services | A notification shown by Huawei; tapping it opens the app on the call. |

When a call stops ringing (the caller hung up, it was answered elsewhere, no
answer), a silent `call.ended` message takes the ringing screen down. It never
goes through PushKit: Apple stops delivering VoIP pushes to an app that gets
one without showing a call.

## Server setup (operator)

1. **A name for the relay.** A DNS A record, e.g. `turn.tastylife.cd`, pointing
   at the server. Not behind Cloudflare's proxy (UDP must reach the server).
2. **Settings** in `deploy/.env` (or the SOPS file, [secrets.md](secrets.md)):

   ```
   COMPOSE_PROFILES=...,calls
   TURN_HOST=turn.tastylife.cd
   # TURN_SECRET: made by deploy/release.sh on first use when "calls" is on;
   # with SOPS, add it yourself: openssl rand -hex 32
   TURN_PORT=3478
   TURN_MIN_PORT=49160
   TURN_MAX_PORT=49360
   # Only behind a NAT (the public address is not on the server's own card):
   TURN_EXTERNAL_IP=
   # TURN over TLS (optional, below): 0 off, 5349, or 443 on a second address
   TURN_TLS_PORT=0
   TURN_TLS_DIR=./turn-tls
   TURN_LISTEN_IP=
   ```

   The API reads `TURN_HOST`, `TURN_PORT`, `TURN_SECRET` and
   `TURN_CREDENTIAL_TTL_SECONDS` (default 5400; must stay longer than the
   longest call plus the ringing). Optional: `CALLS_STUN_URLS` (extra STUN
   servers), `CALLS_RING_SECONDS`, `CALLS_WINDOW_MINUTES_AFTER`,
   `CALLS_MAX_MINUTES`, `TURN_TLS_PORT` (0: no `turns:`; see "TURN over TLS"
   below).
3. **Firewall** (Ansible): `tastylife_turn_enabled: true` in the inventory,
   ports equal to the settings above. It opens:

   | Port | Protocol | What |
   | --- | --- | --- |
   | 3478 (`TURN_PORT`) | UDP and TCP | STUN and TURN |
   | 49160-49360 (`TURN_MIN_PORT`-`TURN_MAX_PORT`) | UDP | relayed sound; each relayed call uses about two ports, so 200 ports carry about 100 relayed calls at once |
   | 5349 or 443 (`TURN_TLS_PORT`, only when set; `tastylife_turn_tls_port`) | TCP | TURN over TLS |

   coturn runs on the server's own network (`network_mode: host`, like the
   admin VPN); Docker publishes no port for it, so the host firewall is what
   lets traffic in.
4. **Release**: `deploy/release.sh` starts the relay (`coturn` service, image
   `coturn/coturn:4.18.0-r0`). Logs: `deploy/tl logs coturn`.
5. **Check**: in the console's call log a test call shows "Answered" with a
   length; on the server, `deploy/tl logs coturn` shows an allocation for a
   call between two phones on mobile data.

What the relay is allowed to do: only shared-secret passwords
(`--use-auth-secret`; the secret is written to a file inside the container,
never on its command line), UDP relays only, quotas per user and in total,
about 512 kbit/s per relayed call at most, and **no relaying to private or
local addresses** (so it cannot be used to reach the server's own network).

Bandwidth: a call is about 40-50 kbit/s each way (Opus). A relayed call
passes both directions through the server: about 0.7 MB per minute.

**iPhone ringing with the app closed (PushKit)**, once the apps have the Voice
over IP capability (next section): in the push service's settings
`APNS_VOIP_ENABLED=true`, with the same `APNS_KEY_PATH`, `APNS_KEY_ID`,
`APNS_TEAM_ID` as Live Activities, and `APNS_VOIP_CUSTOMER_BUNDLE_ID`,
`APNS_VOIP_DRIVER_BUNDLE_ID` if the bundle ids differ from the iPhone apps'
`com.hagobsarkissian.tastylife` (the customer one follows
`APNS_CUSTOMER_BUNDLE_ID`) / `com.tastylife.driver`. The topic is
`<bundle id>.voip`; `APNS_ENVIRONMENT=sandbox` for builds run from Xcode.
Without it, iPhones get the ordinary alert (above).

## The apps: what the Mac developer must do

The code is in place; it has **not been compiled** (no Flutter here). In order:

1. **Packages.** `packages/tastylife_calls` (new, shared by both apps) uses
   `flutter_webrtc: ^1.7.0` and `flutter_callkit_incoming: ^3.1.6`. Run
   `flutter pub get` in `packages/tastylife_calls`, `apps/customer` and
   `apps/driver`, then `flutter analyze` and `flutter test` in all three, and
   commit both apps' `pubspec.lock`. `cd ios && pod install` in both apps.
2. **iOS capabilities** (Xcode, Runner target, both apps): Signing &
   Capabilities > **Push Notifications**, and **Background Modes** with
   **Voice over IP**, **Audio, AirPlay and Picture in Picture** and **Remote
   notifications** (Info.plist already lists `voip`, `audio`,
   `remote-notification`). The driver app's entitlements file is not in git:
   Xcode creates it with `aps-environment`.
3. **Add the new files to the Runner target** in Xcode (the Xcode project is
   not in git): `ios/Runner/en.lproj/InfoPlist.strings` and
   `ios/Runner/fr.lproj/InfoPlist.strings` (the microphone sentence in
   English and French), in both apps.
4. **AppDelegate.swift** (both apps) now registers for PushKit after the
   plugins and reports each VoIP push to CallKit through
   `SwiftFlutterCallkitIncomingPlugin`. Check it compiles against
   flutter_callkit_incoming 3.1.x (`flutter_callkit_incoming.Data(id:nameCaller:handle:type:)`,
   `showCallkitIncoming(_:fromPushKit:)`, `setDevicePushTokenVoIP(_:)`).
5. **VoIP push key**: the APNs **token key (.p8)** already used for Live
   Activities works for VoIP pushes; no separate certificate. If the team
   uses certificates instead, make a "VoIP Services Certificate" for each
   bundle id - but the push service here signs with the .p8 key.
6. **Builds with PushKit**: add `--dart-define=CALLS_PUSHKIT=true` once the
   capability is on and the server has `APNS_VOIP_ENABLED=true`; the apps then
   send their VoIP token (`voip_token` on `POST /devices`). Without it the
   apps work, and closed iPhones get the ordinary alert.
7. **Android**: the manifests have `RECORD_AUDIO`, `MODIFY_AUDIO_SETTINGS`,
   `USE_FULL_SCREEN_INTENT` (and for the customer `VIBRATE`, `WAKE_LOCK`);
   `android/app/proguard-rules.pro` keeps WebRTC and the call screens in
   release builds. Check `minSdk` meets both plugins'. Google Play asks
   calling apps to declare the **full-screen intent** use (Play Console > App
   content). On Android 14 and later the customer must allow full-screen
   notifications for a call to open full screen on a locked phone; otherwise
   it rings as a notification.
8. **Export compliance**: WebRTC brings its own encryption (DTLS-SRTP, through
   BoringSSL). Both apps answer `ITSAppUsesNonExemptEncryption = false`;
   standard encryption for communication is normally exempt, but confirm the
   answer with whoever owns the App Store account before the next upload.
9. **Test on two real phones** (simulators have no push and no real audio):
   - customer on Wi-Fi, driver on mobile data, and both on mobile data (this
     is the case the relay is for);
   - each side calling the other: app open, app in the background, app
     closed, phone locked;
   - answer from the system screen, decline, let it ring out, the caller
     hanging up while it rings;
   - mute, speaker, a call longer than a minute, walking out of Wi-Fi during
     a call ("Reconnecting…");
   - the microphone permission refused, then allowed in Settings;
   - answering on the system screen while the app was closed: the app must
     open straight into the call. If it shows Answer again, the call was not
     recognised as answered: check the keys `FlutterCallkitIncoming.activeCalls()`
     returns (`CallKitRinger.answeredCalls` reads `isAccepted`);
   - an iPhone answering from the lock screen: the sound must work (CallKit
     activates the audio; if there is none, hook
     `didActivateAudioSession` to WebRTC's audio session in AppDelegate);
   - after delivery: calls work for 30 minutes, then are refused;
   - the console's order page lists every call with the right length.

## API

`POST /customer/orders/{order}/calls`, `POST /driver/delivery/{delivery}/calls`
start a call (201). Then, for the two people on it only: `GET /calls/current`,
`GET /calls/{call}`, `POST /calls/{call}/accept`, `/decline`, `/end`
(`reason`: `hangup`, `failed`, `network`), `POST /calls/{call}/signals`
(`signals`: up to 30 of `{kind: offer|answer|candidate, payload}`),
`GET /calls/{call}/signals?after=<id>`. Refusals: `409 CALL_NOT_ALLOWED` with
`details.reason` (`busy`, `window_closed`, `no_driver`, `not_party`,
`not_callee`, `not_ringing`, `ended`, `too_many_signals`). Console:
`GET /admin/orders/{order}/calls` (`admin.order.view`). Details in
`apps/api/api.json`.

Code: `app/Application/Deliveries/DeliveryCalls.php` (the rules),
`CallIceServers.php` (relay passwords), `app/Http/Api/V1/Calls/CallController.php`,
`app/Jobs/SendCallPush.php`, `apps/push-notifications/src/senders/apns_voip.ts`,
`packages/tastylife_calls` (the call state machine `CallController`, WebRTC,
CallKit), `apps/*/lib/features/calls`.

## TURN over TLS

Some networks (hotel and office Wi-Fi, some company phones) let nothing out
but web traffic: plain TURN on 3478 is blocked there and a call cannot
connect. With TURN over TLS the relay also listens for encrypted TCP on
`TURN_TLS_PORT`, which looks like web traffic, and the API adds
`turns:TURN_HOST:TURN_TLS_PORT?transport=tcp` to each call's relay addresses
(`CallIceServers`; the phones try it after UDP and TCP). Off by default.

1. **Choose the port.**
   - **5349**, the standard TURN-over-TLS port: simplest; passes most
     filters that allow any encrypted traffic.
   - **443**, for the strictest networks: only on a *second* public address
     of the server, because Caddy already uses 443 on the first. Put that
     address in `TURN_LISTEN_IP` (the relay then listens only there, for
     every port) and make `TURN_HOST` point at it.
2. **The certificate.** A normal certificate for `TURN_HOST` (Let's Encrypt
   works), as two files in `TURN_TLS_DIR` (default `deploy/turn-tls/`, kept
   out of git): `fullchain.pem` and `privkey.pem`. The relay does not run as
   root inside its container, so both files must be readable by any user
   (`644`); keep the folder itself on the server only (`deploy/` is not
   reachable from outside, and only operators log in). One way, with certbot
   on the server, using a DNS challenge (Caddy holds port 80):

   ```
   certbot certonly --manual --preferred-challenges dns -d turn.tastylife.cd
   install -m 644 /etc/letsencrypt/live/turn.tastylife.cd/fullchain.pem deploy/turn-tls/
   install -m 644 /etc/letsencrypt/live/turn.tastylife.cd/privkey.pem deploy/turn-tls/
   ```

   Renewal: copy the renewed files the same way (a certbot `--deploy-hook`
   does it by itself). The relay checks the files every ten minutes and
   restarts by itself when they change, so the new certificate is used
   without anyone touching it; calls relayed at that moment reconnect.
3. **Settings**: `TURN_TLS_PORT=5349` (or 443 and `TURN_LISTEN_IP`) in
   `deploy/.env`. The API and the relay both read it.
4. **Firewall**: `tastylife_turn_tls_port: 5349` (or 443) in the Ansible
   inventory opens it for TCP.
5. **Release**: `deploy/release.sh` refuses to go on when `TURN_TLS_PORT` is
   set and either file is missing (the relay would not start); it says which.
6. **Check**: `openssl s_client -connect turn.tastylife.cd:5349
   -servername turn.tastylife.cd </dev/null` shows the certificate; a test
   call from a network that blocks UDP (or with the phone's VPN forcing TCP
   443) shows "Answered" in the console's call log, and
   `deploy/tl logs coturn` shows a TLS allocation.

Only TLS 1.2 and newer (`--no-tlsv1 --no-tlsv1_1`); DTLS stays off. The
relay's other limits (private addresses refused, quotas) apply the same.
`deploy/tests/compose-test.sh` checks that it is off by default, that the
certificate folder is mounted read-only, and that the port reaches both the
relay and the API.

## Not done yet

- The customer's in-app call button shows while the order is on its way;
  after delivery only the driver can call back (the server allows both for 30
  minutes).
- iPhone: the audio session handover between CallKit and WebRTC
  (`didActivateAudioSession`) is left to the plugin; see the test list above.
