# TastyLife Push Notification Service

Reads notifications from Kafka and sends them to phones:

- **Firebase Cloud Messaging** for iPhones and Android phones
- **Huawei Push Kit** for Huawei phones without Google services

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
- **No keys, no sending.** Without Firebase or Huawei keys, that provider's
  notifications are written to the log and reported delivered, so the rest of
  the chain can be tried first.
- **Health.** `GET /health` on `HEALTH_PORT` (8090) answers 200 while reading.

The message formats are in [src/contract.ts](src/contract.ts).

## Settings

| Variable | Default | |
| --- | --- | --- |
| `KAFKA_BROKERS` | (required) | e.g. `kafka:9092` |
| `FCM_CREDENTIALS` | | Path to the Firebase service-account JSON |
| `HMS_APP_ID`, `HMS_CLIENT_ID`, `HMS_CLIENT_SECRET` | | Huawei AppGallery Connect app credentials |
| `PUSH_TOPIC` / `PUSH_RESULTS_TOPIC` / `PUSH_DEAD_LETTER_TOPIC` | `push.notifications` / `push.results` / `push.notifications.dead` | |
| `KAFKA_GROUP_ID` | `push-notifications` | Run more copies with the same group to share the work |
| `KAFKA_PARTITIONS`, `KAFKA_REPLICATION_FACTOR` | 3, 1 | Used when creating missing topics |
| `HEALTH_PORT` | 8090 | |

## Development

```bash
pnpm install --filter push-notifications
pnpm --filter push-notifications typecheck
pnpm --filter push-notifications test            # unit tests
KAFKA_TEST_BROKERS=localhost:9092 pnpm --filter push-notifications test   # plus a real Kafka round trip
```

The image is `deploy/push.Dockerfile`; it runs as `push-notifications` in
`deploy/compose.yml`.
