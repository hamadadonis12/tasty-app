# Kubernetes (audit G-66) - ready, not the default

TastyLife runs on one server with Docker Compose, and should for now. A Helm
chart (`deploy/helm/tastylife`) is ready for the day it outgrows that, and is
checked in CI (`helm lint`, rendered and validated with `kubeconform` against
Kubernetes 1.30).

## When to move

Stay on Compose while all of these are true:

- the busiest hour fits on the largest affordable single VPS with CPU below
  60% (Grafana "System");
- a few minutes of downtime for a server restart or provider incident, a few
  times a year, is acceptable ([slo.md](slo.md));
- one or two people run operations.

Move when any of these becomes true:

- one server cannot carry the busiest hour, or needs more than ~16 GB;
- the availability target rises above 99.5% (a single server cannot keep it
  through its own maintenance);
- several teams deploy independently, or the company enters a second city
  with its own load.

The move is mostly a database move: use the cloud's managed PostgreSQL
(with point-in-time recovery), managed Redis and managed Kafka (or Redpanda
Cloud), then install the chart. The application images are the same ones
the single server pulls.

## What the chart contains

| Part | Kind | Scaling | Disruption budget | Probes |
|---|---|---|---|---|
| API (php-fpm + nginx in one pod) | Deployment | HPA on CPU, 2-10 | min 1 available | live `/api/v1/health/live`, ready `/api/v1/health/ready`, start (fpm socket) |
| Realtime (Reverb) | Deployment | HPA on CPU, 2-6 (Redis shares messages) | min 1 | TCP ready, `ops:service-check reverb` live |
| Workers `worker`, `worker-notifications` | Deployments | HPA on CPU **and queue length** (`tastylife_queue_waiting`) | min 1 / 0 | `ops:service-check worker --queue=...` |
| Scheduler | Deployment, 1 replica, Recreate | never | - | `ops:service-check scheduler` |
| Outbox relay (domain events to Kafka) | Deployment, 1 replica; a new pod waits as standby during an update. Only when `config.KAFKA_BROKERS` is set | never | - | `outbox:status --ignore-dead` live (dead events alert instead) |
| Push results | Deployment | fixed | - | - |
| Push Notification Service | Deployment | HPA on CPU, 2-6 | min 1 | `/health` |
| Restaurant portal, admin console | Deployments | HPA on CPU | min 1 / 0 | `/login` |
| Migrations | Job, Helm pre-install/pre-upgrade hook | - | - | - |
| Ingress | three hosts; `/app` to Reverb | - | - | - |

Rolling updates use `maxUnavailable: 0`: a new pod must be ready before an
old one goes. Migrations run as a hook **before** the new pods, so the same
expand/contract rules apply ([deploys.md](deploys.md)).

Every pod runs as a non-root user with all capabilities dropped and the
default seccomp profile. Resources (requests and limits) are set for every
container in `values.yaml`.

## Secrets

The chart never holds a secret. It references an existing Secret
(`secrets.existingSecret`, default `tastylife-secrets`) for `APP_KEY`,
`DB_PASSWORD`, `REDIS_PASSWORD`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`,
`METRICS_TOKEN`, `MIGRATE_DB_USERNAME`/`MIGRATE_DB_PASSWORD` (the schema owner)
and the optional `HMS_CLIENT_ID`/`HMS_CLIENT_SECRET`, and a second Secret with
the Firebase JSON. Create them with External Secrets, Sealed Secrets or SOPS
- not with `--set`.

## Queue-length autoscaling

The worker HPAs can also scale on jobs waiting: set
`workers.<name>.autoscaling.queueMetric.enabled=true` and serve the API's
`tastylife_queue_waiting{queue=...}` as an External metric, with
[prometheus-adapter](https://github.com/kubernetes-sigs/prometheus-adapter)
(a rule exposing `tastylife_queue_waiting` with its `queue` label) or KEDA's
Prometheus scaler. Prometheus scrapes the API's `/api/v1/system/metrics` with
`METRICS_TOKEN`, as `deploy/monitoring/prometheus/prometheus.yml` does.

## Install

```bash
kubectl create namespace tastylife
kubectl -n tastylife create secret generic tastylife-secrets --from-env-file=prod-secrets.env
helm upgrade --install prod deploy/helm/tastylife -n tastylife \
  --set image.tag=v1.4.0 \
  --set hosts.api=api.<domain> --set hosts.restaurant=restaurant.<domain> --set hosts.admin=admin.<domain> \
  --set config.DB_HOST=<managed postgres> --set config.REDIS_HOST=<managed redis> \
  --set config.KAFKA_BROKERS=<brokers> \
  --set ingress.adminAllowedSourceRanges=<office/VPN ranges>
```

`ingress.adminAllowedSourceRanges` is required (the chart refuses to render
without it; `0.0.0.0/0` opens the admin console on purpose). It is the only
admin address control on Kubernetes: the admin VPN, the console's Network
access list and "Request access" are single-server features (Caddy and Docker
Compose; [admin-vpn.md](admin-vpn.md#kubernetes) says why). The chart also
installs NetworkPolicies (`networkPolicy.*`): set the namespace labels of your
ingress controller and Prometheus, or turn them off with
`networkPolicy.enabled=false` on a cluster that does not enforce them.

What the single server does in Caddy and the ingress does not do by itself:
block `/api/v1/admin/*` and `/api/v1/system/metrics` from the internet, the
per-address rate limits and the security headers. Put them in the ingress
controller's configuration or a WAF in front before going live. Meanwhile the
API refuses the admin API and the metrics (404) to any request that does not
name it by an internal name - the service name, a `*.svc.cluster.local` name
or a pod address (`PUBLIC_API_HOST`, set from `hosts.api`, turns that on).
