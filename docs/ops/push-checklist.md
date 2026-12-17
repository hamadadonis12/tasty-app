# Push notifications: the checklist

What has to be true for a notification to reach a phone, in order, and how
to check each step. Written after staging (13 Dec 2026) showed "4 of 4
people · 0 phones" in admin Messages and no notification arrived.

The chain:

```
API ──► Kafka (push.notifications) ──► push service ──► Firebase ──► Apple (iPhone) / Google (Android) ──► phone
 ▲                                          │
 └──────── push-results reader ◄── Kafka (push.results: each phone's result, and the service's status every minute)
```

A link that is missing now **says so**: the push service reports every push
it could not send as "not sent" with the reason, and the admin
**Push health** page (Platform menu; Super admin) shows it in plain words.
`ops:monitor` raises an alert for the same problems.

Do every step below for **staging** with the staging Firebase project
(`tastylife-staging`), and again for **production** with `tastylife-prod`
([firebase.md](firebase.md) lists both projects and their apps).

## 1. The Firebase key on the server (FCM_CREDENTIALS)

Without it the push service sends nothing (Push health: "The push service
has no Firebase key").

1. Firebase console > the project > ⚙ Project settings > **Service
   accounts** > Firebase Admin SDK > **Generate new private key**. A JSON
   file downloads. It is a secret: never put it in git, chat or email.
2. Copy it to the server, into the stack's `deploy/secrets/` folder, named
   `firebase.json`:
   - staging: `/opt/tastylife-staging/deploy/secrets/firebase.json`
   - production: `/opt/tastylife/deploy/secrets/firebase.json`

   ```bash
   scp tastylife-staging-firebase.json root@SERVER:/opt/tastylife-staging/deploy/secrets/firebase.json
   ssh root@SERVER 'chown root:1000 /opt/tastylife-staging/deploy/secrets/firebase.json && chmod 640 /opt/tastylife-staging/deploy/secrets/firebase.json'
   # group 1000 is the push service's node user; root-only (600) and it cannot read the key
   ```
3. In the settings file (`deploy/.env.staging` for staging, `deploy/.env`
   for production, or its SOPS form, [secrets.md](secrets.md)) set:

   ```
   FCM_CREDENTIALS=/run/secrets/tastylife/firebase.json
   ```

   That is the path **inside** the container: `deploy/secrets/` is mounted
   there read-only, for the push service only.
4. Restart the push service and read its first lines:

   ```bash
   cd /opt/tastylife-staging                     # or /opt/tastylife
   deploy/tl --staging up -d push-notifications  # production: deploy/tl up -d push-notifications
   deploy/tl --staging logs --tail 30 push-notifications
   ```

   Good: `push notification service started` and **no** line saying
   `FCM_CREDENTIALS not set`. If it says `FCM_CREDENTIALS is not a Firebase
   service-account file`, the wrong file was copied.
5. The project id in the key must be the project the apps were built with:
   Push health shows "Firebase project: tastylife-staging". A mismatch shows
   as "The app on this phone belongs to another Firebase project".

The Cloud Messaging API (V1) must be on in the project (it is, since 12 Dec
2026). If Push health says "The Firebase key may not send", turn it on in
Google Cloud console > APIs & Services > Firebase Cloud Messaging API.

## 2. The Apple key in Firebase (every iPhone notification)

Firebase hands iPhone notifications to Apple. Without the Apple key in
Firebase, every iPhone push fails, Android works (Push health: "Apple key
missing in Firebase").

1. Apple Developer > Certificates, Identifiers & Profiles > **Keys** > "+" >
   name it "TastyLife push", tick **Apple Push Notifications service
   (APNs)** > Continue > Register > **Download** the `.p8` file (possible
   only once; keep it safe). Note the **Key ID** shown, and your **Team ID**
   (top right of the developer site).
2. Firebase console > the project > ⚙ Project settings > **Cloud
   Messaging** > Apple app configuration. For **each** iPhone app
   (customer `com.hagobsarkissian.tastylife` and driver
   `com.tastylife.driver`): APNs Authentication Key > **Upload** > the
   `.p8`, its Key ID and the Team ID.
3. Do it in **both** projects (staging and production). One `.p8` works for
   both and for every app of the team.

Each iPhone app also needs the Push Notifications capability in Xcode
(Signing & Capabilities) and Background Modes > Remote notifications; both
apps' projects already have them.

## 3. Optional keys

- **Huawei phones without Google services**: AppGallery Connect > the app >
  App information: `HMS_APP_ID`, and the OAuth 2.0 client: `HMS_CLIENT_ID`,
  `HMS_CLIENT_SECRET`, in the same settings file. Without them, Huawei
  phones without Google get nothing (Push health: Huawei "Not set").
- **iPhone order card on the lock screen (Live Activity)** and **iPhone call
  rings**: the same `.p8` on the server too, `APNS_KEY_PATH`,
  `APNS_KEY_ID`, `APNS_TEAM_ID` ([ios-live-activity.md](ios-live-activity.md),
  [in-app-calls.md](in-app-calls.md)).

After changing any of them: `deploy/tl [--staging] up -d push-notifications`.

## 4. The other containers

All must be running (`deploy/tl [--staging] ps`):

| Container | Does | If stopped, Push health says |
|---|---|---|
| `kafka` | carries notifications and results | "could not be handed over" |
| `push-notifications` | sends them | "No word from the push service" |
| `push-results` | reads results and the service's status back | "No word from the push service" |
| `outbox-relay` | hands campaign pushes to Kafka | "Campaign notifications have waited..." |
| `worker-notifications` | turns events into pushes (the notifications queue) | the queue alert from `ops:monitor` |

## 5. Phone builds with the Firebase files

A build without the Firebase files never asks for permission and never gets
a token: that was staging's "0 phones".

```bash
scripts/mobile/firebase-config.sh staging      # test builds (staging server)
scripts/mobile/firebase-config.sh production   # store builds
```

Then build as usual ([mobile-release.md](mobile-release.md)). The script
copies `google-services.json` and `GoogleService-Info.plist` for both apps;
in Xcode the plist must be in the Runner target. A staging build must talk
to the staging server and a production build to production: a phone's token
only works with the key of the project it was built with.

## 6. On the phone

1. Install the new build, open it and sign in.
2. Answer **Allow** when it asks for notifications. If "Don't allow" was
   tapped once: iPhone Settings > TastyLife > Notifications > Allow;
   Android Settings > Apps > TastyLife > Notifications > on. Then open the
   app again: it registers its token when it opens.
3. Admin > Push health > "Phones that can receive notifications": the
   phone's app and system now count one more "With a working token".

## 7. Check and test

1. Admin > **Push health**. The top card should read "Notifications can be
   sent". Anything else is listed there with what to do.
2. "Send a test notification": choose the app, type the person's phone
   number (+243…) or email, send. The page says whether it left the server;
   press "Check again" after a few seconds to see each phone's result:
   - "Reached the phone's service": Firebase accepted it; it shows on the
     phone within seconds (unless the phone is off or in Do Not Disturb).
   - "Not sent" with a reason: fix what the reason says (most often the
     Firebase key on the server, or the Apple key in Firebase).
   - "Token no longer valid": the app was removed or reinstalled on that
     phone; open the app again to register a new token.
3. Place a test order: the customer gets "Order placed", then each step.
4. Marketing > Ready-made automatic campaigns: add the ones you want, read
   them, launch them. They respect consent ("Offers and news" on, and the
   recorded marketing consent), quiet hours (21:00 to 08:00 in the
   customer's time zone) and the limit of 3 marketing messages a week.

## SQL: which phones have a token

On the server: `deploy/tl [--staging] exec postgres psql -U tastylife tastylife`
(the database is `tastylife` in both stacks).

```sql
-- Phones per app and system, with and without a working token.
select app, platform,
       count(*)                                                  as phones,
       count(token) filter (where unregistered_at is null)      as with_token,
       count(*) - count(token) filter (where unregistered_at is null) as without_token
from device_tokens
group by app, platform
order by app, platform;

-- One person's phones (by their login id), newest first. The token itself
-- is a credential: only its last characters are shown.
select id, app, platform, push_service, model, app_version, locale,
       right(token, 8) as token_end, last_seen_at, unregistered_at
from device_tokens
where user_id = 123
order by last_seen_at desc;

-- The last 50 push results and why (kept 7 days).
select created_at, app, platform, service, status, reason, left(error, 120) as error
from push_results
order by id desc
limit 50;

-- Results of the last day, by outcome and reason.
select status, reason, count(*)
from push_results
where created_at > now() - interval '1 day'
group by status, reason
order by count(*) desc;
```

`unregistered_at` set means Firebase said the token is dead; the API forgets
it at the next check (`push:settle-results`, every five minutes) unless the
whole window looked like a broken key (then every token is kept).

## The app side: Firebase installation ids

The push package (`packages/tastylife_push`) registers with Firebase's newer
`register()` / `onRegistered` calls (firebase_messaging 17), which give a
Firebase installation id instead of the old registration token. Firebase only
turns this on with a flag in each app:

- Android: `firebase_messaging_installation_id_enabled` = `true` in `android/app/src/main/AndroidManifest.xml`.
- iPhone: `FirebaseMessagingInstallationIdEnabled` = `YES` in `ios/Runner/Info.plist` (not in `GoogleService-Info.plist`).

Both apps carry these flags from 15 Dec 2026, checked by `test/android_manifest_test.dart`.
Builds made before that never reported a push id ("0 of N phones" on Push
health even after "Allow"), so phones need a build made after this change.
The server sends with the `token` field, which accepts both kinds of id.
