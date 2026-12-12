#!/usr/bin/env bash
#
# Prometheus's configuration and alert rules, the alert routing Alertmanager
# is started with (for no receiver, and for all of them), and the Grafana
# dashboards (audits G-59, G-74).
#
#   deploy/tests/monitoring-test.sh        (needs promtool and amtool)
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)/monitoring"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

echo "==> Prometheus"
promtool check config --syntax-only "$root/prometheus/prometheus.yml"
promtool check rules "$root/prometheus/alerts.yml"
promtool test rules "$root/prometheus/alerts.test.yml"

echo "==> Alertmanager, as its entry point writes it"
for receivers in none all; do
    sed -e "s|/alertmanager/alertmanager.yml|$work/alertmanager.yml|" -e 's|^exec .*||' \
        "$root/alertmanager/entrypoint.sh" > "$work/entrypoint.sh"
    if [ "$receivers" = all ]; then
        ALERT_WEBHOOK_URL=https://oncall.example/hook ALERT_SLACK_WEBHOOK_URL=https://hooks.slack.com/services/T/B/X \
        ALERT_EMAIL_TO=ops@example.com ALERT_SMTP_HOST=smtp.example.com ALERT_EMAIL_FROM=no-reply@example.com \
        STATUS_WEBHOOK_TOKEN=status-token \
        ALERT_SLACK_CHANNEL='#alerts' ALERT_ENVIRONMENT=production sh "$work/entrypoint.sh"
    else
        ALERT_SLACK_CHANNEL='#alerts' ALERT_ENVIRONMENT=production sh "$work/entrypoint.sh"
    fi
    amtool check-config "$work/alertmanager.yml"
done

echo "==> Grafana dashboards"
python3 - "$root/grafana/dashboards" <<'PY'
import glob, json, sys
for path in sorted(glob.glob(sys.argv[1] + "/*.json")):
    d = json.load(open(path))
    assert d.get("uid") and d.get("title"), path
    ids = [p["id"] for p in d["panels"]]
    assert len(ids) == len(set(ids)), f"{path}: duplicate panel ids"
    for p in d["panels"]:
        assert p["targets"] and all(t.get("expr") for t in p["targets"]), f"{path}: panel {p['title']} has no query"
    print(f"{path.split('/')[-1]}: {len(ids)} panels")
PY
