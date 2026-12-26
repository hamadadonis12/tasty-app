import { ApiError, api } from "@/lib/api";
import { Card, Empty, ErrorPanel, ReadOnlyNotice, PageHeader } from "@/components/ui";
import { IntegrationPanel } from "@/components/integration-panel";
import type { PosIntegration } from "@/lib/integration-types";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import { getLocale, getT } from "@/lib/i18n/server";
import { DeveloperLink } from "@/components/developer-link";

export const dynamic = "force-dynamic";

/**
 * Integrations: the branch's POS (docs/integrations/pos-api.md).
 *
 * TastyLife sets the connection up with the POS company; the restaurant
 * switches it on here, gives the POS the location id and an API key, enters
 * the POS's webhook address, chooses which events to send, tests it, and
 * reads the delivery log.
 */
export default async function IntegrationsPage() {
  const t = await getT();
  const locale = await getLocale();
  const permissions = await myPermissions();

  if (permissions !== null && !permissions.includes("owner.staff.manage")) {
    return <ErrorPanel title={t("integrations.title")} detail={t("integrations.notAllowed")} />;
  }

  const branch = await selectedBranch(await ownedRestaurants());

  if (branch.isAll || branch.id === "") {
    return (
      <>
        <h1 className="tl-title">{t("integrations.title")}</h1>
        {branch.isAll && <ReadOnlyNotice text={t("common.readOnlyNotice")} />}
        <Empty title={t("common.chooseBranch")} detail={t("integrations.chooseBranch")} />
      </>
    );
  }

  let data: PosIntegration;

  try {
    data = await api<PosIntegration>(`/owner/branches/${branch.id}/integration`);
  } catch (error) {
    return <ErrorPanel title={t("integrations.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  return (
    <>
      <PageHeader title={t("integrations.pageTitle")} detail={t("integrations.intro")} />

      <p
        role="status"
        className={`flex flex-wrap items-center gap-2 rounded-[1.125rem] border px-5 py-3.5 text-sm ${
          data.connection === null ? "border-line bg-muted text-ink-muted" : "border-success/30 bg-success-soft text-ink"
        }`}
      >
        <span aria-hidden="true" className={`h-2.5 w-2.5 rounded-full ${data.connection === null ? "bg-line-strong" : "bg-success"}`} />
        {data.connection === null ? t("integrations.bannerNone") : <b className="font-semibold text-success">{t("integrations.bannerConnected")}</b>}
      </p>

      <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <Tile
          mark="POS"
          tone="bg-[#1c5fb8]"
          title={t("integrations.tilePos")}
          detail={t("integrations.tilePosDetail")}
          state={data.connection === null ? t("integrations.notConnected") : t("integrations.connected")}
          on={data.connection !== null}
          action={data.connection === null ? null : { href: "#pos", label: t("integrations.settings") }}
        />
        <Tile
          mark="K"
          tone="bg-[#1f1a14]"
          title={t("integrations.tilePrinter")}
          detail={t("integrations.tilePrinterDetail")}
          state={t("integrations.onThisComputer")}
          on
          action={{ href: "/orders", label: t("integrations.settings") }}
        />
        <Tile
          mark="CSV"
          tone="bg-[#0e7a44]"
          title={t("integrations.tileSheet")}
          detail={t("integrations.tileSheetDetail")}
          state={t("integrations.ready")}
          on
          action={{ href: "/menu-table", label: t("integrations.open") }}
        />
      </ul>

      <div id="pos" className="scroll-mt-28">
        {data.connection === null ? (
          <Card title={t("integrations.pos")}>
            <Empty title={t("integrations.none")} detail={t("integrations.noneDetail")} />
            <div className="mt-4 border-t border-line pt-4">
              <p className="mb-3 text-sm text-ink-muted">{t("integrations.developerIntro")}</p>
              <DeveloperLink />
            </div>
          </Card>
        ) : (
          <IntegrationPanel branchId={branch.id} data={data} locale={locale} />
        )}
      </div>
    </>
  );
}

/** One connected app or tool: its mark, what it does, whether it is on, and where to set it. */
function Tile({
  mark,
  tone,
  title,
  detail,
  state,
  on,
  action,
}: {
  mark: string;
  tone: string;
  title: string;
  detail: string;
  state: string;
  on: boolean;
  action: { href: string; label: string } | null;
}) {
  return (
    <li className="flex flex-col gap-4 rounded-[1.125rem] border border-line bg-surface p-5">
      <div className="flex items-start gap-3">
        <span aria-hidden="true" className={`inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-[0.7rem] font-bold text-white ${tone}`}>
          {mark}
        </span>
        <span className="min-w-0">
          <span className="block font-semibold text-ink">{title}</span>
          <span className="block text-sm text-ink-muted">{detail}</span>
        </span>
      </div>
      <div className="mt-auto flex items-center justify-between gap-3">
        <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${on ? "bg-success-soft text-success" : "bg-muted text-ink-muted"}`}>{state}</span>
        {action && (
          <a href={action.href} className="inline-flex min-h-9 items-center rounded-control border border-line-strong px-3.5 text-sm font-semibold text-ink hover:bg-muted">
            {action.label}
          </a>
        )}
      </div>
    </li>
  );
}
