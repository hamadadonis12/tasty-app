import { Card, Empty, ErrorPanel, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader, ViewTabs, FilterBar, FilterField, filterControl } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { EMAIL_STATUSES, type MailStatus, type SentEmail } from "@/lib/email-types";
import { getLocale, getT } from "@/lib/i18n/server";
import { codeLabel } from "@/lib/labels";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

const TONE = { sent: "good", not_delivered: "warn", not_sent: "bad", failed: "bad" } as const;

/**
 * Emails sent (staging report, finding 1): every email the platform tried
 * to send - owner invitations, password links, access requests, notices about
 * a restaurant's papers - with what became of it. Staging sent nothing for
 * days and nobody could tell; this page, and its red warning when the server
 * has no mail service, make that visible in a minute.
 */
export default async function EmailsPage({
  searchParams,
}: {
  searchParams: Promise<{ status?: string; email?: string; page?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;
  const page = pageParam(filters.page);
  const status = (EMAIL_STATUSES as readonly string[]).includes(filters.status ?? "") ? filters.status : undefined;
  const email = filters.email && /^[^\s@]+@[^\s@]+$/.test(filters.email.trim()) ? filters.email.trim().slice(0, 190) : undefined;

  const query = new URLSearchParams({ page: String(page) });
  if (status) query.set("status", status);
  if (email) query.set("email", email);

  let emails: SentEmail[];
  let mail: MailStatus | null;
  let paging: { perPage: number; total: number | null };

  try {
    const result = await apiPage<SentEmail>(`/admin/emails?${query}`);
    emails = result.items;
    mail = (result.meta.mail as MailStatus | undefined) ?? null;
    paging = { perPage: result.perPage, total: result.total };
  } catch (error) {
    return <LoadFailure what={t("emails.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("emails.title")} description={t("emails.intro")} />

      {mail && !mail.delivers && <ErrorPanel title={t("emails.noMailService")} detail={t("emails.noMailServiceDetail")} />}

      <ViewTabs
        label={t("page.filters")}
        items={[
          { href: "/emails", label: t("emails.all"), current: !status },
          ...EMAIL_STATUSES.map((s) => ({ href: `/emails?status=${s}`, label: t(`emails.status.${s}` as MessageKey), current: status === s })),
        ]}
      />

      <FilterBar action="/emails" active={Boolean(email)} clearHref={status ? `/emails?status=${status}` : "/emails"} submitLabel={t("orders.find")}>
        {status && <input type="hidden" name="status" value={status} />}
        <FilterField label={t("emails.searchLabel")} grow>
          <input name="email" type="email" defaultValue={email ?? ""} className={filterControl} placeholder="name@example.com" />
        </FilterField>
      </FilterBar>

      <Card>
        {emails.length === 0 ? (
          <Empty title={t("emails.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("src_audit_page.when")}</th>
                <th className="py-2 pr-3">{t("emails.to")}</th>
                <th className="py-2 pr-3">{t("emails.subject")}</th>
                <th className="py-2 pr-3">{t("emails.result")}</th>
              </tr>
            }
          >
            {emails.map((row) => (
              <tr key={row.id} className="align-top">
                <td className="py-2 pr-3 whitespace-nowrap text-black/60">{shortDateTime(row.created_at, locale)}</td>
                <td className="py-2 pr-3">{row.to}</td>
                <td className="py-2 pr-3">
                  {row.subject || "—"}
                  <span className="block text-xs text-black/60">{codeLabel(t, "emailKind", row.kind)}</span>
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={TONE[row.status]}>{t(`emails.status.${row.status}` as MessageKey)}</Pill>
                  {row.error && <span className="mt-1 block max-w-md text-xs text-red-800">{row.error}</span>}
                </td>
              </tr>
            ))}
          </Table>
        )}

        <Pager path="/emails" params={{ status, email }} page={page} perPage={paging.perPage} total={paging.total} shown={emails.length} />
        <p className="mt-3 text-xs text-black/65">{t("emails.footnote")}</p>
      </Card>
    </>
  );
}
