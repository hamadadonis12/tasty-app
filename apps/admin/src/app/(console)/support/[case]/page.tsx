import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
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
      {c.message && <blockquote className="border-l-4 border-black/10 pl-3 text-sm">{c.message}</blockquote>}

      <Card title={t("ops.targets")}>
        <p className="text-sm">
          {t("ops.answerBy")}: {shortDateTime(c.respond_by, locale)} {c.response_breached && <Pill tone="bad">{t("ops.targetMissed")}</Pill>}
        </p>
        <p className="text-sm">
          {t("ops.resolveBy")}: {shortDateTime(c.resolve_by, locale)} {c.resolution_breached && <Pill tone="bad">{t("ops.targetMissed")}</Pill>}
        </p>
      </Card>

      {c.status !== "resolved" && (
        <Card title={t("ops.decide")}>
          <div className="space-y-3">
            {c.status === "open" && (
              <ActionForm action={actOnCase} submitLabel={t("ops.acknowledge")}>
                <input type="hidden" name="case" value={c.id} />
                <input type="hidden" name="action" value="acknowledge" />
                <Field label={t("ops.note")} name="note" />
              </ActionForm>
            )}
            <ActionForm action={actOnCase} submitLabel={t("ops.assign")} tone="quiet">
              <input type="hidden" name="case" value={c.id} />
              <input type="hidden" name="action" value="assign" />
              <Choice label={t("ops.team")} name="team" defaultValue={c.team_code ?? undefined} options={setup.teams.map((x) => ({ value: x.code, label: x.name }))} />
              <Choice
                label={t("ops.assignee")}
                name="assignee_id"
                options={[{ value: "", label: "—" }, ...(team?.members ?? []).map((m) => ({ value: m.id, label: m.name }))]}
              />
            </ActionForm>
            <ActionForm action={actOnCase} submitLabel={t("ops.resolve")}>
              <input type="hidden" name="case" value={c.id} />
              <input type="hidden" name="action" value="resolve" />
              <Choice
                label={t("ops.resolution")}
                name="resolution_code"
                options={(["answered", "fixed", "duplicate", "no_response", "other"] as const).map((r) => ({ value: r, label: t(`ops.caseResolution.${r}`) }))}
              />
              <Field label={t("ops.note")} name="note" />
            </ActionForm>
            {/* Seen by the customer in the app (TL-011); a note stays with staff. */}
            {c.requester && c.source === "customer" && (
              <ActionForm action={actOnCase} submitLabel={t("ops.replyToCustomer")}>
                <input type="hidden" name="case" value={c.id} />
                <input type="hidden" name="action" value="reply" />
                <Field label={t("ops.replyHint")} name="note" required className="min-w-64" />
              </ActionForm>
            )}
            <ActionForm action={actOnCase} submitLabel={t("ops.addNote")} tone="quiet">
              <input type="hidden" name="case" value={c.id} />
              <input type="hidden" name="action" value="note" />
              <Field label={t("ops.note")} name="note" required className="min-w-64" />
            </ActionForm>
          </div>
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
              <td className="py-2 pr-3">{shortDateTime(e.occurred_at, locale)}</td>
              <td className="py-2 pr-3">{codeLabel(t, "caseEvent", e.action)}</td>
              <td className="py-2 pr-3">{e.actor ?? "—"}</td>
              <td className="py-2 pr-3">{e.note}</td>
            </tr>
          ))}
        </Table>
      </Card>
    </>
  );
}
