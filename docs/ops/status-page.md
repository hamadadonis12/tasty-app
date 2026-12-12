# Status page and app remote settings

Enterprise gaps package A8. Two things customers, restaurants and drivers see
when something is wrong or changing:

1. **The public status page** at `status.<domain>`: is TastyLife working, and
   what is the team doing about it.
2. **Remote settings for the apps** (`GET /api/v1/system/config`): forced or
   gentle updates, maintenance mode, support contacts and feature switches,
   changed on the admin console without a new app release.

## 1. The status page

### What it shows

Four components, named the way customers think of them
(`apps/api/config/status_page.php`):

| Component | Shown as | Alerts that mark it |
|---|---|---|
| `api` | App and website | ApiDown, HighErrorRate, SlowResponses, DatabaseDown, RedisDown |
| `ordering` | Ordering and delivery | StrandedOrders, NoOrdersDuringOpeningHours, SlowDeliveries, UrgentQueueBacklog |
| `payments` | Payments | PaymentFailures |
| `notifications` | Notifications | PushNotificationsBehind |

An alert with a `component` label naming one of these marks that component
whatever its name. Every other alert (disk, backups, monitoring itself) stays
internal and never reaches the page. Alert names and summaries are never
shown publicly, only the plain state.

Each component's state, in this order:

1. an administrator's choice on the console (Status page > State);
2. the worst alert firing for it: sev1 = Down, sev2 = Partly down,
   sev3 = Slower than usual;
3. an open "planned maintenance" note naming it = Maintenance;
4. otherwise Working normally.

Below the components: incident notes written by administrators in English and
French, open ones first, resolved ones for 14 days.

### How it is put together

```
Prometheus --alerts--> Alertmanager --webhook--> API  POST /api/v1/admin/status-alerts
                                                   |   (private network only, token)
Admin console (Status page) ----------------------> API  /admin/status-page/*
                                                   |
                                                   +--> writes storage/app/public/status/status.json
Browser --> Caddy status.<domain>
              /            -> deploy/status-page/ (index.html, status.js, status.css)
              /live.json   -> API GET /api/v1/system/status  (cached 30 s)
              /snapshot.json -> the status.json copy, served by Caddy itself
```

The page asks `/live.json` every minute. If the API does not answer, it
reads `/snapshot.json` (the copy the API saved at the last change) and says
"our servers are not answering; this may be out of date". So the page still
says something useful while PHP or the database is down.

**Limit, said plainly:** the page runs on the same server as everything else.
If the whole server or Caddy is down, so is the page. The alerts that phone
the person on call do not depend on it. For a page that survives a full
outage, also subscribe to a hosted status page provider (Better Stack,
Instatus, Atlassian Statuspage) and point it at `https://status.<domain>/live.json`
or keep it updated by hand; the enterprise gaps list keeps that as an owner
decision.

### Setting it up

In `deploy/.env` on the server:

```
STATUS_HOST=status.tastylife.cd          # DNS A/AAAA record to this server first
STATUS_WEBHOOK_TOKEN=<openssl rand -hex 32>
```

Then release as usual (`deploy/release.sh`). Caddy gets the certificate by
itself. The token goes to both the API (`compose.yml`, api settings) and
Alertmanager (`compose.monitoring.yml`); Alertmanager then sends every alert
to `http://web:8080/api/v1/admin/status-alerts` as well as to the team, and
resends every 5 minutes, so an alert lost during a restart is made up.

Without `STATUS_HOST` the site answers only on `http://status.localhost`.
Without `STATUS_WEBHOOK_TOKEN` the webhook does not exist (404) and states
change only by hand; the console says so.

The webhook path is under `/api/v1/admin`, which Caddy and
`HideInternalRoutesOnPublicHost` refuse from the internet; the token is
checked on top of that.

### During an incident

1. Open the admin console > **Status page** (needs `admin.feature.manage`).
2. If the alerts have not marked the right component (or have marked one
   that is fine), set its state by hand, with a short public note. Set it
   back to "Follow the alerts" afterwards.
3. **Publish a note**: title and message in English and French, impact,
   status (Investigating), the components it touches.
4. Add updates as things move: Cause found, Fixed and watching, Resolved.
   A resolved note stays on the page for 14 days.

For planned work, publish a note with impact "Planned maintenance" before
it starts; the components it names show Maintenance until it is resolved.
Every change is in the audit trail (`status.incident_*`,
`settings.status_page.changed`).

## 2. Remote settings for the apps

`GET /api/v1/system/config?app=customer&platform=android&version=1.4.0`,
public, cached a minute. Answer (inside `data`):

- `flags`: feature switch name -> on/off, only for the switches chosen on
  the console (from `config/features.php`);
- `versions`: per app and phone system, `minimum`, `latest`, `force`,
  `store_url`;
- `update` (when app, platform and version are given): `status` is
  `force` (below the minimum with force on: the app stops at an update
  screen), `soft` (below the minimum without force, or below the latest: a
  prompt the person can close) or `none`;
- `maintenance`: `active` for this app, `message` in `en` and `fr`, `until`;
- `support`: phone, email, WhatsApp;
- `refresh_after_seconds`.

The customer and driver apps ask at start and when they come back to the
foreground, at most once per `refresh_after_seconds`
(`lib/services/remote_config.dart` reads the answer; the screens are in
`apps/customer/lib/widgets/remote_config_gate.dart` and
`apps/driver/lib/features/remote_config/remote_config_gate.dart`). If the
request fails, the apps carry on as before: a broken settings call must
never lock people out. The customer app's older update banner (from
`GET /app/version`) takes precedence over the new gentle prompt, so the
customer is not asked twice.

Changed on the console > **App settings** (`admin.feature.manage`). The
starting values come from `config/client_config.php`, which reads the same
`*_APP_MINIMUM_VERSION` / `*_APP_LATEST_VERSION` settings as the older
`GET /app/version`. That older endpoint still reads only those settings,
so after changing versions on the console, also set them in `deploy/.env`
at the next release (or switch `AppVersionController` to `ClientConfig`; a
one-line change kept out of this package because the file belongs to
another area).

Raise a minimum version only once the new version is live in both stores.
Use maintenance mode for planned work that would make the apps fail anyway
(a database migration that locks tables); the API itself keeps answering.
