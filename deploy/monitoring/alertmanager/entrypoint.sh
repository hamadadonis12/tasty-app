#!/bin/sh
#
# Writes Alertmanager's configuration from the settings and starts it
# (audits G-74, G-75). Alertmanager does not read variables in its
# configuration file, and the receiver URLs are secrets, so the file is made
# here, in the container's private data volume, readable by it alone.
#
# Where alerts go, by severity (docs/ops/incident-response.md):
#   sev1 - every configured receiver, repeated every 30 minutes until fixed;
#   sev2 - every configured receiver, repeated every 4 hours;
#   sev3 - every configured receiver, once a day.
# Receivers: ALERT_WEBHOOK_URL (an on-call service such as PagerDuty,
# Opsgenie or Better Stack, which phones the person on call),
# ALERT_SLACK_WEBHOOK_URL, ALERT_EMAIL_TO. With none set, alerts are only
# visible in Alertmanager and Grafana - release.sh warns about it.
#
# With STATUS_WEBHOOK_TOKEN set, every alert is also sent to the API, which
# shows the public ones on the status page (docs/ops/status-page.md). It is
# resent every 5 minutes, so a message lost while the API restarts is made up.
set -eu

config=/alertmanager/alertmanager.yml
umask 077

{
    echo "global:"
    echo "  resolve_timeout: 5m"
    if [ -n "${ALERT_EMAIL_TO:-}" ] && [ -n "${ALERT_SMTP_HOST:-}" ]; then
        echo "  smtp_smarthost: '${ALERT_SMTP_HOST}:${ALERT_SMTP_PORT:-587}'"
        echo "  smtp_from: '${ALERT_EMAIL_FROM}'"
        echo "  smtp_auth_username: '${ALERT_SMTP_USERNAME:-}'"
        echo "  smtp_auth_password: '${ALERT_SMTP_PASSWORD:-}'"
        echo "  smtp_require_tls: true"
    fi
    echo "route:"
    echo "  receiver: team"
    echo "  group_by: [alertname, queue]"
    echo "  group_wait: 30s"
    echo "  group_interval: 5m"
    echo "  repeat_interval: 4h"
    echo "  routes:"
    if [ -n "${STATUS_WEBHOOK_TOKEN:-}" ]; then
        echo "    - receiver: status-page"
        echo "      group_by: [alertname, component]"
        echo "      group_wait: 10s"
        echo "      group_interval: 1m"
        echo "      repeat_interval: 5m"
        echo "      continue: true"
    fi
    echo "    - matchers: ['severity=\"sev1\"']"
    echo "      receiver: team"
    echo "      repeat_interval: 30m"
    echo "    - matchers: ['severity=\"sev3\"']"
    echo "      receiver: team"
    echo "      repeat_interval: 24h"
    echo "inhibit_rules:"
    echo "  # While the API is down, its other alerts say nothing new."
    echo "  - source_matchers: ['alertname=\"ApiDown\"']"
    echo "    target_matchers: ['alertname=~\"HighErrorRate|SlowResponses|UrgentQueueBacklog|QueueBacklog|NoOrdersDuringOpeningHours\"']"
    echo "  - source_matchers: ['alertname=\"DatabaseDown\"']"
    echo "    target_matchers: ['alertname=~\"HighErrorRate|ApiDown|StrandedOrders\"']"
    echo "  - source_matchers: ['alertname=\"DiskAlmostFull\"']"
    echo "    target_matchers: ['alertname=\"DiskFillingUp\"']"
    echo "receivers:"
    echo "  - name: team"
    if [ -n "${ALERT_WEBHOOK_URL:-}" ]; then
        echo "    webhook_configs:"
        echo "      - url: '${ALERT_WEBHOOK_URL}'"
        echo "        send_resolved: true"
    fi
    if [ -n "${ALERT_SLACK_WEBHOOK_URL:-}" ]; then
        echo "    slack_configs:"
        echo "      - api_url: '${ALERT_SLACK_WEBHOOK_URL}'"
        echo "        channel: '${ALERT_SLACK_CHANNEL}'"
        echo "        send_resolved: true"
        echo "        title: '[${ALERT_ENVIRONMENT}] {{ .CommonLabels.severity }} {{ .CommonLabels.alertname }} ({{ .Status }})'"
        echo "        text: '{{ range .Alerts }}{{ .Annotations.summary }} Runbook: {{ .Annotations.runbook }}{{ \"\\n\" }}{{ end }}'"
    fi
    if [ -n "${ALERT_EMAIL_TO:-}" ] && [ -n "${ALERT_SMTP_HOST:-}" ]; then
        echo "    email_configs:"
        echo "      - to: '${ALERT_EMAIL_TO}'"
        echo "        send_resolved: true"
    fi
    if [ -n "${STATUS_WEBHOOK_TOKEN:-}" ]; then
        echo "  - name: status-page"
        echo "    webhook_configs:"
        echo "      - url: 'http://web:8080/api/v1/admin/status-alerts'"
        echo "        send_resolved: true"
        echo "        http_config:"
        echo "          authorization:"
        echo "            type: Bearer"
        echo "            credentials: '${STATUS_WEBHOOK_TOKEN}'"
    fi
} > "$config"

exec /bin/alertmanager --config.file="$config" --storage.path=/alertmanager
