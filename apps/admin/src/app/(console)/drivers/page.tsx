import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { ExportForm, mayExport } from "@/components/export-form";
import { LoadFailure } from "@/components/load-failure";
import { Popover } from "@/components/menus";
import { PageHeader } from "@/components/page";
import { decideKyc } from "@/lib/actions";
import { ApiError, apiPage, money } from "@/lib/api";
import { getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { codeLabel } from "@/lib/labels";
import { currentUser } from "@/lib/session";
import { pageParam } from "@/components/pager";

export const dynamic = "force-dynamic";

const VIEWS = ["online", "delivering", "cash", "suspended"] as const;
const VEHICLES = ["moto", "bicycle", "car"] as const;
const KYC = ["pending", "approved", "rejected", "suspended"] as const;

type BoardRow = {
  id: string;
  name: string;
  company: string | null;
  vehicle: string | null;
  now: "delivering" | "at_restaurant" | "free" | "offline" | "suspended";
  rating: number | null;
  earned_month_minor: number;
  cash_minor: number;
  cash_over_limit: boolean;
  kyc_status: string;
};
type Company = { id: string | null; name: string | null; status: string; drivers: number; online: number; rating: number | null; on_time_percent: number | null };
type Meta = { counts: Record<"all" | (typeof VIEWS)[number], number>; companies: Company[]; documents_to_check: number; currency: string };

const NOW: Record<BoardRow["now"], string> = {
  delivering: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
  at_restaurant: "bg-[var(--k-info-bg)] text-[var(--k-info-text)]",
  free: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]",
  offline: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]",
  suspended: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
};

/**
 * Drivers and delivery companies on one page, as the portal redesign draws
 * it (Dec 2026). Each company hires, schedules and pays its drivers in the
 * logistics portal; here TastyLife checks papers, suspends and watches
 * quality across all of them.
 */
export default async function DriversPage({
  searchParams,
}: {
  searchParams: Promise<{ view?: string; company?: string; vehicle?: string; kyc_status?: string; page?: string; search?: string }>;
}) {
  const t = await getT();
  const asked = await searchParams;
  const page = pageParam(asked.page);
  const kept = {
    view: VIEWS.find((v) => v === asked.view),
    company: asked.company && /^(tastylife|[0-9a-f-]{36})$/i.test(asked.company) ? asked.company : undefined,
    vehicle: VEHICLES.find((v) => v === asked.vehicle),
    kyc_status: KYC.find((k) => k === asked.kyc_status),
    search: asked.search?.trim().slice(0, 120) || undefined,
  };
  const query = new URLSearchParams({ page: String(page) });
  for (const [k, v] of Object.entries(kept)) if (v) query.set(k, v);

  let rows: BoardRow[];
  let meta: Meta;
  let total: number | null;
  let perPage: number;
  try {
    const result = await apiPage<BoardRow>(`/admin/drivers/board?${query}`);
    rows = result.items;
    meta = result.meta as unknown as Meta;
    total = result.total;
    perPage = result.perPage;
  } catch (error) {
    return <LoadFailure what={t("src_drivers_page.drivers")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }
  const permissions = (await currentUser())?.permissions ?? null;
  const can = (p: string) => permissions === null || permissions.includes(p);

  const link = (change: Partial<Record<keyof typeof kept, string | undefined>>) => {
    const q = new URLSearchParams();
    for (const [k, v] of Object.entries({ ...kept, ...change })) if (v) q.set(k, v);
    return `/drivers${q.size ? `?${q}` : ""}`;
  };
  const companyName = (id: string | undefined) => (id === "tastylife" ? t("lmap.tastylifeOwn") : meta.companies.find((c) => c.id === id)?.name);
  const menu = (label: string, on: boolean, options: { label: string; href: string; on: boolean }[]) => (
    <Popover label={label} width="w-60" buttonClassName={`tl-btn-quiet !h-10 !rounded-xl ${on ? "!border-ink" : ""}`} button={<>{label} <span aria-hidden="true">▾</span></>}>
      <ul className="m-0 max-h-80 list-none overflow-y-auto p-0">
        {options.map((o) => (
          <li key={o.href}>
            <Link href={o.href} className={`flex min-h-9 items-center rounded-[10px] px-2.5 text-[13px] hover:bg-muted ${o.on ? "font-extrabold" : "font-medium"}`}>
              <span className="flex-1 truncate">{o.label}</span>
              {o.on && <span aria-hidden="true">✓</span>}
            </Link>
          </li>
        ))}
      </ul>
    </Popover>
  );

  return (
    <>
      <PageHeader
        title={t("hub.drivers")}
        description={t("drv.desc")}
        actions={
          <>
            <Link href={link({ kyc_status: "pending", view: undefined })} className="tl-btn-quiet !h-10 !rounded-xl">
              {t("drv.documentsToCheck", { count: meta.documents_to_check })}
            </Link>
            {mayExport(permissions) && (
              <Popover label={t("page.download")} width="w-80" buttonClassName="tl-btn-quiet !h-10 !rounded-xl" button={t("orders.downloadCsv")}>
                <ExportForm kind="drivers" filters={{ kyc_status: kept.kyc_status }} permissions={permissions} />
              </Popover>
            )}
            {can("admin.fleet.manage") && (
              <Link href="/fleets" className="inline-flex h-10 items-center rounded-xl bg-primary px-3.5 text-[13px] font-bold text-on-primary hover:bg-primary-hover">
                {t("drv.addCompany")}
              </Link>
            )}
          </>
        }
      />

      {/* One card per delivery company, then TastyLife's own drivers. */}
      <section aria-label={t("drv.companies")} className="grid grid-cols-1 gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        {meta.companies.map((c) => {
          const id = c.id ?? "tastylife";
          const name = c.name ?? t("lmap.tastylifeOwn");
          const active = c.status === "active";
          return (
            <Link
              key={id}
              href={link({ company: kept.company === id ? undefined : id })}
              aria-current={kept.company === id ? "true" : undefined}
              className={`flex flex-col gap-3 rounded-2xl border bg-surface px-[18px] py-4 hover:bg-[var(--kit-row)] ${kept.company === id ? "outline outline-2 outline-ink" : ""}`}
            >
              <span className="flex items-start gap-3">
                <span aria-hidden="true" className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-[var(--kit-dark)] text-[13px] font-extrabold text-white">
                  {initialsOf(name)}
                </span>
                <span className="min-w-0 flex-1">
                  <span className="line-clamp-2 block text-base font-extrabold leading-tight">{name}</span>
                  <span className="block text-xs text-ink-muted">{t("drv.driversOnline", { drivers: c.drivers, online: c.online })}</span>
                </span>
                <span
                  className={`inline-flex shrink-0 items-center gap-1.5 rounded-full px-2 py-[2px] text-xs font-bold ${active ? "bg-[var(--k-good-bg)] text-[var(--k-good-text)]" : "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]"}`}
                >
                  <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                  {t(active ? "drv.active" : c.status === "suspended" ? "drv.suspendedCompany" : "drv.underReview")}
                </span>
              </span>
              <span className="flex gap-4 text-xs text-ink-muted">
                <span>
                  {t("drv.rating")} <b className="text-ink">{c.rating ?? "—"}</b>
                </span>
                <span>
                  {t("drv.onTime")} <b className="text-ink">{c.on_time_percent === null ? "—" : `${c.on_time_percent}%`}</b>
                </span>
              </span>
            </Link>
          );
        })}
      </section>

      <div className="flex flex-wrap items-center gap-2.5">
        <nav className="tl-seg max-w-full overflow-x-auto" aria-label={t("drv.views")}>
          <Link href={link({ view: undefined })} aria-current={kept.view ? undefined : "page"}>
            {t("orders.view_all")} <span className="tabular-nums">{meta.counts.all}</span>
          </Link>
          {VIEWS.map((v) => (
            <Link key={v} href={link({ view: v })} aria-current={kept.view === v ? "page" : undefined}>
              {t(`drv.view_${v}` as MessageKey)} <span className="tabular-nums">{meta.counts[v]}</span>
            </Link>
          ))}
        </nav>
        <div className="flex-1" />
        {kept.kyc_status && (
          <Link href={link({ kyc_status: undefined })} className="inline-flex items-center gap-2 rounded-full border bg-surface px-3 py-1 text-[13px] font-semibold">
            {t(`drv.kyc_${kept.kyc_status}` as MessageKey)} <span aria-label={t("page.clearFilters")}>×</span>
          </Link>
        )}
        {menu(companyName(kept.company) ?? t("drv.company"), Boolean(kept.company), [
          { label: t("drv.anyCompany"), href: link({ company: undefined }), on: !kept.company },
          ...meta.companies.map((c) => ({ label: c.name ?? t("lmap.tastylifeOwn"), href: link({ company: c.id ?? "tastylife" }), on: kept.company === (c.id ?? "tastylife") })),
        ])}
        {menu(kept.vehicle ? codeLabel(t, "vehicle", kept.vehicle) : t("drv.vehicle"), Boolean(kept.vehicle), [
          { label: t("drv.anyVehicle"), href: link({ vehicle: undefined }), on: !kept.vehicle },
          ...VEHICLES.map((v) => ({ label: codeLabel(t, "vehicle", v), href: link({ vehicle: v }), on: kept.vehicle === v })),
        ])}
      </div>

      <section className="overflow-hidden rounded-2xl border bg-surface">
        {rows.length === 0 ? (
          <p className="m-0 px-5 py-10 text-center text-[13px] text-ink-muted">{t("drv.none")}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[900px] border-collapse text-[13px]">
              <thead>
                <tr className="text-left text-xs font-semibold text-ink-muted">
                  {["drv.colDriver", "drv.colVehicle", "drv.colNow", "drv.rating", "drv.colEarned", "drv.colCash"].map((k) => (
                    <th key={k} className="px-3.5 py-3 font-semibold">
                      {t(k as MessageKey)}
                    </th>
                  ))}
                  <th className="px-3.5 py-3">
                    <span className="sr-only">{t("refunds.colActions")}</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {rows.map((d) => (
                  <tr key={d.id} className="border-t border-[var(--kit-row)]">
                    <td className="px-3.5 py-2.5">
                      <span className="flex items-center gap-2.5">
                        <span aria-hidden="true" className="inline-flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full bg-[var(--k-info-bg)] text-[11px] font-extrabold text-[#141414]">
                          {initialsOf(d.name)}
                        </span>
                        <span className="min-w-0">
                          <span className="block truncate font-bold">{d.name}</span>
                          <span className="block truncate text-xs text-ink-muted">{d.company ?? t("lmap.tastylifeOwn")}</span>
                        </span>
                      </span>
                    </td>
                    <td className="px-3.5 py-2.5">{d.vehicle ? codeLabel(t, "vehicle", d.vehicle) : "—"}</td>
                    <td className="px-3.5 py-2.5">
                      <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-[3px] text-xs font-bold ${NOW[d.now]}`}>
                        <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                        {t(`drv.now_${d.now}` as MessageKey)}
                      </span>
                      {d.kyc_status === "pending" && <span className="mt-1 block text-xs text-[var(--k-warn-text)]">{t("drv.papersToCheck")}</span>}
                    </td>
                    <td className="px-3.5 py-2.5 tabular-nums">{d.rating === null ? "—" : `★ ${d.rating}`}</td>
                    <td className="whitespace-nowrap px-3.5 py-2.5 tabular-nums">{money(d.earned_month_minor, meta.currency)}</td>
                    <td className={`whitespace-nowrap px-3.5 py-2.5 font-extrabold tabular-nums ${d.cash_over_limit ? "text-[var(--k-bad-text)]" : ""}`}>{money(d.cash_minor, meta.currency)}</td>
                    <td className="px-3.5 py-2.5">
                      <span className="flex justify-end gap-2">
                        <Link href={`/drivers/${d.id}`} className="tl-btn-quiet !h-9 !rounded-[10px]">
                          {t("drv.profile")}
                        </Link>
                        {can("admin.driver.kyc.decide") &&
                          (d.now === "suspended" ? (
                            <ActionForm action={decideKyc} submitLabel={t("drv.lift")} className="contents">
                              <input type="hidden" name="driver" value={d.id} />
                              <input type="hidden" name="decision" value="approved" />
                            </ActionForm>
                          ) : (
                            <Popover label={t("drv.suspend")} width="w-72" buttonClassName="tl-btn-quiet !h-9 !rounded-[10px]" button={t("drv.suspend")}>
                              <ActionForm action={decideKyc} submitLabel={t("drv.suspend")} tone="danger" className="grid gap-2 p-1 text-sm">
                                <input type="hidden" name="driver" value={d.id} />
                                <input type="hidden" name="decision" value="suspended" />
                                <Field label={t("drv.suspendWhy")} name="reason" required />
                              </ActionForm>
                            </Popover>
                          ))}
                      </span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <nav className="flex flex-wrap items-center justify-between gap-3 text-[13px]" aria-label={t("pager.label")}>
        <span className="tabular-nums text-ink-muted">{t("drv.showing", { shown: rows.length, total: total ?? rows.length })}</span>
        <span className="flex gap-2">
          {page > 1 && (
            <Link href={`${link({})}${link({}).includes("?") ? "&" : "?"}page=${page - 1}`} className="tl-btn-quiet !h-10 !rounded-xl">
              {t("pager.previous")}
            </Link>
          )}
          {(total === null ? rows.length >= perPage : page * perPage < total) && (
            <Link href={`${link({})}${link({}).includes("?") ? "&" : "?"}page=${page + 1}`} className="tl-btn-quiet !h-10 !rounded-xl">
              {t("pager.next")}
            </Link>
          )}
        </span>
      </nav>
    </>
  );
}

function initialsOf(name: string): string {
  return (
    name
      .split(/\s+/)
      .filter((w) => /^[\p{L}\p{N}]/u.test(w))
      .slice(0, 2)
      .map((w) => w[0]!.toUpperCase())
      .join("") || "·"
  );
}
