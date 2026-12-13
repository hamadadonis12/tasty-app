import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { PushResults } from "@/components/push-results";
import { PushTestForm } from "@/components/push-test-form";
import { Card, Pill, Table } from "@/components/ui";
import { ApiError, api, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { PushHealthReport } from "@/lib/push-types";
import { problemKey, reasonKey } from "@/lib/push-words";

export const dynamic = "force-dynamic";

/**
 * Push health (owner request, 13 Dec 2026: "check the push notification and
 * make the automatic push notifications work"). In plain words: is the push
 * service running and does it have its keys, how many phones can receive a
 * push, what happened to the last 50 pushes and why, and a test
 * notification to one person. No key or secret is ever shown.
 */
export default async function PushHealthPage() {
  const t = await getT();
  const locale = await getLocale();

  let report: PushHealthReport;
  try {
    report = await api<PushHealthReport>("/admin/push-health");
  } catch (error) {
    return <LoadFailure what={t("push.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const s = report.service;
  const yesNo = (on: boolean) => <Pill tone={on ? "good" : "bad"}>{t(on ? "push.set" : "push.notSet")}</Pill>;
  const withToken = report.phones.reduce((n, p) => n + p.with_token, 0);
  const allPhones = report.phones.reduce((n, p) => n + p.phones, 0);

  return (
    <>
      <PageHeader title={t("push.title")} description={t("desc.pushHealth")} />

      <Card title={report.ok ? t("push.allGood") : t("push.needsAttention")}>
        {report.ok ? (
          <p className="text-sm text-emerald-800">{t("push.allGoodDetail")}</p>
        ) : (
          <ul className="grid gap-2 text-sm">
            {report.problems.map((p) => (
              <li key={p} className="rounded-lg bg-red-50 px-3 py-2 text-red-900">
                {t(problemKey(p))}
              </li>
            ))}
          </ul>
        )}
      </Card>

      <Card title={t("push.service")}>
        {!report.kafka ? (
          <p className="text-sm">{t(report.api_sender_configured ? "push.directWithKey" : "push.directWithoutKey")}</p>
        ) : s === null ? (
          <p className="text-sm">{t("push.neverHeard")}</p>
        ) : (
          <div className="grid gap-3 text-sm">
            <p>
              <Pill tone={s.silent || !s.reading ? "bad" : "good"}>{t(s.silent ? "push.silent" : s.reading ? "push.running" : "push.notReading")}</Pill>{" "}
              {t("push.lastHeard", { date: shortDateTime(s.received_at, locale) })}
              {s.started_at && <span className="block text-xs text-black/60">{t("push.startedAt", { date: shortDateTime(s.started_at, locale) })}</span>}
            </p>
            <Table
              head={
                <tr>
                  <th className="py-2 pr-3">{t("push.provider")}</th>
                  <th className="py-2 pr-3">{t("push.keys")}</th>
                  <th className="py-2 pr-3">{t("push.forWhat")}</th>
                </tr>
              }
            >
              <tr>
                <td className="py-2 pr-3">Firebase</td>
                <td className="py-2 pr-3">
                  {yesNo(s.providers.fcm.configured)}
                  {s.providers.fcm.project_id && <span className="block text-xs text-black/60">{t("push.project", { project: s.providers.fcm.project_id })}</span>}
                </td>
                <td className="py-2 pr-3 text-xs">{t("push.forFirebase")}</td>
              </tr>
              <tr>
                <td className="py-2 pr-3">Huawei</td>
                <td className="py-2 pr-3">{yesNo(s.providers.hms.configured)}</td>
                <td className="py-2 pr-3 text-xs">{t("push.forHuawei")}</td>
              </tr>
              <tr>
                <td className="py-2 pr-3">Apple</td>
                <td className="py-2 pr-3">
                  {yesNo(s.providers.apns.configured)}
                  <span className="block text-xs text-black/60">{s.providers.apns.environment}</span>
                </td>
                <td className="py-2 pr-3 text-xs">{t("push.forApple")}</td>
              </tr>
              <tr>
                <td className="py-2 pr-3">{t("push.calls")}</td>
                <td className="py-2 pr-3">{yesNo(s.providers.apns_voip.configured)}</td>
                <td className="py-2 pr-3 text-xs">{t("push.forCalls")}</td>
              </tr>
            </Table>
            <p className="text-xs text-black/65">
              {t("push.sinceStart", {
                notifications: s.counts.notifications ?? 0,
                delivered: s.counts.delivered ?? 0,
                failed: s.counts.failed ?? 0,
              })}
            </p>
            {s.last_failure && (
              <p className="text-xs">
                {t("push.lastFailure", { date: shortDateTime(s.last_failure.at, locale) })}{" "}
                {reasonKey(s.last_failure.reason) ? t(reasonKey(s.last_failure.reason)!) : s.last_failure.error}
              </p>
            )}
          </div>
        )}
        {report.handover_failures.last_hour > 0 && (
          <p className="mt-3 text-sm text-red-800">
            {t("push.handover", { count: report.handover_failures.last_hour, error: report.handover_failures.last?.error ?? "" })}
          </p>
        )}
        {report.outbox_waiting > 0 && <p className="mt-2 text-sm text-red-800">{t("push.outbox", { count: report.outbox_waiting })}</p>}
      </Card>

      <Card title={t("push.phones")} description={t("push.phonesSummary", { with: withToken, all: allPhones })}>
        {report.phones.length === 0 ? (
          <p className="text-sm text-black/60">{t("push.noPhones")}</p>
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("push.app")}</th>
                <th className="py-2 pr-3">{t("push.system")}</th>
                <th className="py-2 pr-3">{t("push.withToken")}</th>
                <th className="py-2 pr-3">{t("push.withoutToken")}</th>
              </tr>
            }
          >
            {report.phones.map((p) => (
              <tr key={`${p.app}-${p.platform}`}>
                <td className="py-2 pr-3">{t(p.app === "driver" ? "push.app.driver" : "push.app.customer")}</td>
                <td className="py-2 pr-3">{p.platform}</td>
                <td className="py-2 pr-3 tabular-nums">{p.with_token}</td>
                <td className="py-2 pr-3 tabular-nums">{p.without_token}</td>
              </tr>
            ))}
          </Table>
        )}
        <p className="mt-2 text-xs text-black/60">{t("push.withoutTokenHelp")}</p>
      </Card>

      <Card title={t("push.test.title")} description={t("push.test.intro")}>
        <PushTestForm />
      </Card>

      <Card title={t("push.results.title")} description={t("push.results.intro")}>
        <PushResults rows={report.recent} />
      </Card>
    </>
  );
}
