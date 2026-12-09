# tastylife_push

Shared by the customer and driver apps: the phone's identity (sent with
every sign-up and sign-in) and push notifications.

| Phone | Push through | Build settings (`--dart-define`) |
| --- | --- | --- |
| iPhone | Firebase (APNs key uploaded in Firebase) | `FIREBASE_PROJECT_ID`, `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_IOS_API_KEY`, `FIREBASE_IOS_APP_ID`, `FIREBASE_IOS_BUNDLE_ID` |
| Android with Google services | Firebase | `FIREBASE_PROJECT_ID`, `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_ANDROID_API_KEY`, `FIREBASE_ANDROID_APP_ID` |
| Huawei | Huawei Push Kit | `HMS_APP_ID` |

The values come from the Firebase console (Project settings > Your apps) and
AppGallery Connect (your app > App information). Each app (customer, driver)
is a separate Firebase app and a separate AppGallery app, with its own values.
Without them a build simply has no push, and everything else works.

iPhones also need, once, in Xcode: Signing & Capabilities > + Push
Notifications, and + Background Modes > Remote notifications; and in
Firebase, the APNs authentication key (Project settings > Cloud Messaging).

The Huawei token comes from the apps' own Android code (MainActivity and
TastyHmsService), which calls the HMS SDK.
