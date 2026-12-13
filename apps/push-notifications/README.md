# TastyLife Push Notification Service

Reads notifications from Kafka and sends them to phones:

- **Firebase Cloud Messaging** for iPhones and Android phones
- **Huawei Push Kit** for Huawei phones without Google services
- **Apple (APNs) directly** for iPhone Live Activities only: the order card on
  the lock screen and in the Dynamic Island while the app is closed, which
  Firebase cannot send

The API never talks to Firebase or Huawei. It writes one message per person to
`push.notifications`, already translated for each of their phones. This
service sends it and writes each phone's outcome to `push.results`, which the
API reads (`php artisan push:results`) to forget dead tokens.

```
API worker ──► push.notifications ──► this service ──► Firebase / Huawei ──► phones
     ▲                                     │
     └──────── push.results ◄──────────────┘      (unreadable → push.notifications.dead)
```

## Behaviour

- **At least once.** A message's offset is committed only after its results
  are written, so a crash re-sends rather than loses.
- **Retries.** Passing problems (provider busy, network, expired sign-in) are
  tried three times per phone, with waits of 1 s and 4 s. Dead tokens and
  refused requests are not retried.
- **Expiry.** A notification past its `expires_at` (one hour by default, set by
  the API) is not sent.
- **Delivery offers** (`data.type` `offer.created`, RM-47) must not be missed,
  and are sent differently. Android phones get data only, at high priority,
  with `title`, `body` and `ttl_seconds` in the data: the Driver app builds
  the notification itself (`OfferAlerts.kt`), ringing until answered and full
  screen where Android allows. iPhones get a time-sensitive alert with sound.
  Huawei phones get the notification on the app's `delivery_offers` channel.
  All of them expire with the offer (its `expires_at`, set by the API).
- **Live Activities** (deliveries with service `apns`, data `type`
  `live_activity`, written by the API's `SendLiveActivityUpdate`) go to
  Apple over HTTP/2 with push type `liveactivity` and topic
  `<bundle>.push-type.liveactivity`, signed with the token key (.p8). The
  payload is `aps.event` (`update` or `end`), `aps.timestamp`,
  `aps.content-state` (the app's Swift `ContentState`, as the API built it)
  and, at the end, `aps.dismissal-date`. A card Apple no longer knows (410)
  is reported `unregistered` and the API forgets it.
- **No keys, no sending, and it says so.** Without Firebase or Huawei keys,
  that provider's notifications are written to the log and reported
  **failed** with an error starting `not_configured:` (they used to be
  reported delivered, which hid the missing keys on staging). The admin Push
  health page shows the reason.
- **Apple key missing in Firebase.** When Firebase answers
  `THIRD_PARTY_AUTH_ERROR` (no or wrong Apple .p8 key in Firebase Cloud
  Messaging), the phone's result is failed with `apns_auth_error:`; it is not
  retried as a sign-in problem.
- **Status.** At start-up, every minute (`PUSH_STATUS_INTERVAL_SECONDS`) and
  when it stops, the service writes a status message (`"kind": "status"`,
  [push.status.v1](../../docs/events/push.status.v1.schema.json)) to
  `push.results`: whether it is reading, which providers have keys, the
  Firebase project id, counts since start and the last failure. No secrets.
  The API keeps the latest for the admin Push health page. The same is at
  `GET /status` on the health port.
- **Marketing campaigns.** A campaign's push carries `data.type` `campaign`,
  `campaign_message_id` (also the notification id, so its `delivered`
  result counts in the campaign's results) and, optionally, `image`: an
  HTTPS picture that Firebase (`notification.image`, and `fcm_options.image`
  with `mutable-content` on iPhones) and Huawei show in the notification.
  The API writes campaign pushes to its outbox; the outbox relay puts them
  on `push.notifications` like any other push.
- **A limit per second.** Firebase and Huawei sends each keep to
  `PUSH_MAX_PER_SECOND` (a token bucket: a one-second burst, then a steady
  pace), so a campaign to every customer is not throttled by the provider.
  Sends wait their turn rather than fail. Delivery offers and call pushes
  never wait; Apple Live Activity and call senders are not limited.
- **Health.** `GET /health` on `HEALTH_PORT` (8090) answers 200 while reading.
- **Tracing.** The API puts its request id and W3C traceparent on each
  message as Kafka headers (`x-request-id`, `traceparent`). Every log line
  about that notification carries `request_id`, and the results and
  dead-letter messages carry both headers back (audit G-73).
- **Errors to Sentry** when `SENTRY_DSN` is set, tagged with the request id
  and the release; off without it (audit G-23).

The message formats are JSON Schemas in [docs/events](../../docs/events);
[src/contract.ts](src/contract.ts) is the parser, and
`test/schema-contract.test.ts` checks the two agree (audit G-95).

## Settings

| Variable | Default | |
| --- | --- | --- |
| `KAFKA_BROKERS` | (required) | e.g. `kafka:9092` |
| `FCM_CREDENTIALS` | | Path to the Firebase service-account JSON |
| `HMS_APP_ID`, `HMS_CLIENT_ID`, `HMS_CLIENT_SECRET` | | Huawei AppGallery Connect app credentials |
| `APNS_KEY_PATH`, `APNS_KEY_ID`, `APNS_TEAM_ID` | | Apple token key (.p8) for Live Activities; off when empty |
| `APNS_CUSTOMER_BUNDLE_ID` | `com.hagobsarkissian.tastylife` | The Customer app's iPhone bundle id; the Live Activity topic is `<bundle id>.push-type.liveactivity` (`APNS_BUNDLE_ID` is the old name, still read) |
| `APNS_ENVIRONMENT` | `production` | `sandbox` for builds run from Xcode |
| `APNS_VOIP_ENABLED` | `false` | In-app calls ring on iPhones through Apple PushKit (same key as above); `true` once both apps have the Voice over IP capability ([in-app-calls.md](../../docs/ops/in-app-calls.md)) |
| `APNS_VOIP_CUSTOMER_BUNDLE_ID`, `APNS_VOIP_DRIVER_BUNDLE_ID` | `APNS_CUSTOMER_BUNDLE_ID`, `com.tastylife.driver` | Each app's bundle id; the topic is `<bundle id>.voip` |
| `PUSH_TOPIC` / `PUSH_RESULTS_TOPIC` / `PUSH_DEAD_LETTER_TOPIC` | `push.notifications` / `push.results` / `push.notifications.dead` | |
| `KAFKA_GROUP_ID` | `push-notifications` | Run more copies with the same group to share the work |
| `KAFKA_PARTITIONS`, `KAFKA_REPLICATION_FACTOR` | 3, 1 | Used when creating missing topics |
| `HEALTH_PORT` | 8090 | `/health` and `/status` |
| `PUSH_STATUS_INTERVAL_SECONDS` | 60 | How often the status message is written (at least 10) |
| `PUSH_MAX_PER_SECOND` | 300 | Pushes per second to Firebase and to Huawei, each; `0` for no limit. One copy of the service; with several copies, divide |
| `SENTRY_DSN` | | Error reports; off when empty |
| `SENTRY_ENVIRONMENT`, `SENTRY_RELEASE` | `production`, `APP_VERSION` | |

## Development

```bash
pnpm install --filter push-notifications
pnpm --filter push-notifications typecheck
pnpm --filter push-notifications test            # unit tests
KAFKA_TEST_BROKERS=localhost:9092 pnpm --filter push-notifications test   # plus a real Kafka round trip
```

The image is `deploy/push.Dockerfile`; it runs as `push-notifications` in
`deploy/compose.yml`.
