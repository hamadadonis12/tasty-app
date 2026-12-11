# The gateway, service discovery and configuration (audits G-92, G-93, G-72)

## Caddy is the API gateway

At TastyLife's size a separate gateway product (Kong, Tyk, an AWS API
Gateway) would be one more thing to run, secure and pay for, doing what Caddy
already does in front of every request. `deploy/Caddyfile` is the gateway:

| Gateway job | Where |
|---|---|
| HTTPS, certificates, HTTP/3 | Caddy, automatic |
| Routing by host and path | Sites for the API, restaurant portal, admin console; `/app/*` to Reverb; `/storage/*` from disk |
| Hiding internal endpoints | `/api/v1/admin/*` and `/api/v1/system/metrics` answer 404 from the internet (the console and Prometheus reach them on the private network) |
| Who may reach the admin console | `ADMIN_ALLOWED_IPS` and the admin VPN straight in; any other address asked of the API (`forward_auth`), which also knows the addresses added in the console - see [admin-vpn.md](admin-vpn.md). Only the admin console is limited by address |
| **Rate limits per address**, before PHP runs | SMS-code endpoints `OTP_RATE_PER_MINUTE` (6), sign-in and code checks `AUTH_RATE_PER_MINUTE` (20), portal sign-in forms (20), everything else `API_RATE_PER_MINUTE` (600). These sit **in front of** the API's own limits per account and per phone number (`config/services.php`), which stay the precise ones |
| **Bot and abuse blocking** | `deploy/caddy/blocklist.caddy`: `BLOCKED_IPS`, scanner paths (`/.env`, `/wp-admin`, ...), attack-tool user agents, requests with no user agent |
| **Request size limits** | 1 MB for API requests, 10 MB for menu photo and driver document uploads, 2 MB for portal forms (nginx and PHP repeat the 10 MB limit) |
| **Per-route timeouts** | API 2 s to connect, 35 s for the answer (PHP stops at 30 s); portals 30 s; live updates no read timeout (long-lived) |
| **Request id** | `X-Request-Id` added to every request **that does not already carry one** (an id from an app or an upstream proxy is kept), passed to the API, which returns it in every JSON body (`meta.request_id`) and logs it, so one failure can be followed through Caddy's log, the API's log and Sentry |
| Security headers | HSTS (1 year, subdomains), `nosniff`, referrer policy, permissions policy; portals: a content security policy (scripts, styles, connections only from the portal itself; images also from the API), no framing; API: `default-src 'none'` |
| Retries during a release | `lb_try_duration`: a request that cannot reach a container being replaced is tried on its successor |
| Access log | JSON to the container output, kept 31 days by Loki |

`deploy/tests/caddy-test.sh` runs the real Caddy image in CI and checks the
headers, the block list, the hidden endpoints, the size limit and the rate
limits answer as described.

The rate-limit module is not in the stock Caddy image, so Caddy is built
from `deploy/caddy.Dockerfile` (the official image plus
`github.com/mholt/caddy-ratelimit`), like every other image.

When TastyLife moves to Kubernetes ([kubernetes.md](kubernetes.md)), the
ingress controller (with its own rate-limit and header settings) or a cloud
load balancer with a WAF takes over these jobs.

## Service discovery

Inside the server, services find each other by name on the private Docker
network (`web`, `app`, `reverb`, `postgres`, `redis`, `kafka`); Docker's DNS
answers with every running container of that service, which is what makes
the side-by-side rolling release work ([deploys.md](deploys.md)). In
Kubernetes the chart's Services do the same. Nothing else is needed at this
size: no Consul, no service mesh.

## One place for configuration

Every setting of a running stack comes from **one file per environment**:

| Environment | File |
|---|---|
| Production | `deploy/.env` (or `deploy/.env.sops`, encrypted) |
| Staging | `deploy/.env.staging` (or `.env.staging.sops`) |
| Kubernetes | the chart's values (`config:`) and one Secret |
| A laptop | `apps/api/.env` from `apps/api/.env.example` |

`deploy/.env.example` lists and explains every setting; a test
(`ExampleSettingsTest`) fails CI if it lists one nothing reads, or the API's
example lists one the code does not read. The compose files only map those
settings to the containers that need them - nothing else is configured by
hand on a server. Defaults that suit a 4 GB server are written in
`deploy/compose.yml` beside each setting.

Features that may change without a release (push notifications on, a
provider switched off) are in the admin console's Features page, stored in
the database and audited.
