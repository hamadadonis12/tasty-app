import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Tabs } from "@/components/tabs";
import { Card, Pill, Table } from "@/components/ui";
import { ApiError, api, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { codeLabel } from "@/lib/labels";
import { actOnCase } from "@/lib/operations-actions";
import type { SupportCase, SupportSetup } from "@/lib/operations-types";
import { ActionLink, PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/** One support case: its targets, history, and what to do next (audit G-129). */
export default async function SupportCasePage({ params }: { params: Promise<{ case: string }> }) {
  const { case: id } = await params;
  const t = await getT();
  const locale = await getLocale();
  let c: SupportCase;
  let setup: SupportSetup;

  try {
    [c, setup] = await Promise.all([api<SupportCase>(`/admin/support/cases/${id}`), api<SupportSetup>("/admin/support/teams")]);
  } catch (error) {
    return <LoadFailure what={t("ops.support")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const team = setup.teams.find((x) => x.code === c.team_code);

  return (
    <>
      <PageHeader
        title={c.reference}
        breadcrumbs={[{ label: t("ops.support"), href: "/support" }]}
        badges={<Pill tone={c.status === "resolved" ? "good" : "warn"}>{t(`ops.caseStatus.${c.status}`)}</Pill>}
        description={<>{t(`ops.priorityName.${c.priority}`)} · {codeLabel(t, "supportTopic", c.topic_code)} · {c.requester ?? "—"}</>}
        actions={c.order_id ? <ActionLink href={`/orders/${c.order_id}`}>{c.order_reference}</ActionLink> : undefined}
      />
      <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_420px]">
        <div className="min-w-0 space-y-4">
          {c.message && (
            <Card title={t("ops.caseMessage")}>
              <p className="m-0 whitespace-pre-line text-[14px] leading-6">{c.message}</p>
            </Card>
          )}
          <Card title={t("ops.trail")}>
            <Table
              head={
                <tr>
                  <th className="py-2 pr-3">{t("ops.when")}</th>
                  <th className="py-2 pr-3">{t("ops.what")}</th>
                  <th className="py-2 pr-3">{t("ops.who")}</th>
                  <th className="py-2 pr-3">{t("ops.note")}</th>
                </tr>
              }
            >
              {(c.events ?? []).map((e, i) => (
                <tr key={i}>
                  <td className="whitespace-nowrap py-2 pr-3">{shortDateTime(e.occurred_at, locale)}</td>
                  <td className="py-2 pr-3">{codeLabel(t, "caseEvent", e.action)}</td>
                  <td className="py-2 pr-3">{e.actor ?? "—"}</td>
                  <td className="py-2 pr-3">{e.note}</td>
                </tr>
              ))}
            </Table>
          </Card>
        </div>

        <div className="space-y-4 lg:sticky lg:top-20">
          <Card title={t("ops.targets")}>
            <dl className="m-0 grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
              <dt className="text-ink-muted">{t("ops.answerBy")}</dt>
              <dd className="m-0 text-right font-semibold tabular-nums">
                {shortDateTime(c.respond_by, locale)} {c.response_breached && <Pill tone="bad">{t("ops.targetMissed")}</Pill>}
              </dd>
              <dt className="text-ink-muted">{t("ops.resolveBy")}</dt>
              <dd className="m-0 text-right font-semibold tabular-nums">
                {shortDateTime(c.resolve_by, locale)} {c.resolution_breached && <Pill tone="bad">{t("ops.targetMissed")}</Pill>}
              </dd>
              <dt className="text-ink-muted">{t("ops.team")}</dt>
              <dd className="m-0 text-right font-semibold">{team?.name ?? "—"}</dd>
            </dl>
          </Card>

          {c.status !== "resolved" && (
            <Card title={t("ops.decide")}>
              <Tabs
                label={t("ops.decide")}
                items={[
                  // Seen by the customer in the app (TL-011); a note stays with staff.
                  ...(c.requester && c.source === "customer"
                    ? [{
                        id: "reply",
                        label: t("ops.tabReply"),
                        content: (
                          <ActionForm className="grid gap-3 pt-3 text-sm" action={actOnCase} submitLabel={t("ops.replyToCustomer")}>
                            <input type="hidden" name="case" value={c.id} />
                            <input type="hidden" name="action" value="reply" />
                            <Field type="textarea" label={t("ops.replyHint")} name="note" required className="w-full" />
                          </ActionForm>
                        ),
                      }]
                    : []),
                  {
                    id: "note",
                    label: t("ops.tabNote"),
                    content: (
                      <ActionForm className="grid gap-3 pt-3 text-sm" action={actOnCase} submitLabel={t("ops.addNote")} tone="quiet">
                        <input type="hidden" name="case" value={c.id} />
                        <input type="hidden" name="action" value="note" />
                        <Field type="textarea" label={t("ops.note")} name="note" required className="w-full" />
                      </ActionForm>
                    ),
                  },
                  {
                    id: "assign",
                    label: t("ops.assign"),
                    content: (
                      <ActionForm className="grid gap-3 pt-3 text-sm" action={actOnCase} submitLabel={t("ops.assign")}>
                        <input type="hidden" name="case" value={c.id} />
                        <input type="hidden" name="action" value="assign" />
                        <Choice label={t("ops.team")} name="team" defaultValue={c.team_code ?? undefined} options={setup.teams.map((x) => ({ value: x.code, label: x.name }))} />
                        <Choice
                          label={t("ops.assignee")}
                          name="assignee_id"
                          options={[{ value: "", label: "—" }, ...(team?.members ?? []).map((m) => ({ value: m.id, label: m.name }))]}
                        />
                      </ActionForm>
                    ),
                  },
                  ...(c.status === "open"
                    ? [{
                        id: "acknowledge",
                        label: t("ops.tabAcknowledge"),
                        content: (
                          <ActionForm className="grid gap-3 pt-3 text-sm" action={actOnCase} submitLabel={t("ops.acknowledge")}>
                            <input type="hidden" name="case" value={c.id} />
                            <input type="hidden" name="action" value="acknowledge" />
                            <Field label={t("ops.note")} name="note" className="w-full" />
                          </ActionForm>
                        ),
                      }]
                    : []),
                  {
                    id: "resolve",
                    label: t("ops.tabResolve"),
                    content: (
                      <ActionForm className="grid gap-3 pt-3 text-sm" action={actOnCase} submitLabel={t("ops.resolve")}>
                        <input type="hidden" name="case" value={c.id} />
                        <input type="hidden" name="action" value="resolve" />
                        <Choice
                          label={t("ops.resolution")}
                          name="resolution_code"
                          options={(["answered", "fixed", "duplicate", "no_response", "other"] as const).map((r) => ({ value: r, label: t(`ops.caseResolution.${r}`) }))}
                        />
                        <Field label={t("ops.note")} name="note" className="w-full" />
                      </ActionForm>
                    ),
                  },
                ]}
              />
            </Card>
          )}
        </div>
      </div>
    </>
  );
}
