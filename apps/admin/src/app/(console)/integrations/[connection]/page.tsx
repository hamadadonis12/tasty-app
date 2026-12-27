import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Dot, NOW_PILL, RestaurantHead, RestaurantLinks, isOverview, type Overview } from "@/components/restaurant-head";
import { Pill } from "@/components/ui";
import { ApiError, api, shortDateTime } from "@/lib/api";
import { mayRevealPhone } from "@/lib/contact";
import { BUSINESS_TIME_ZONE, intlTag } from "@/lib/format";
import { changeConnection } from "@/lib/integration-actions";
import type { PosConnection } from "@/lib/integration-types";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentUser } from "@/lib/session";
import type { Restaurant } from "@/lib/types";

export const dynamic = "force-dynamic";

const PANEL = "rounded-2xl border bg-surface p-[18px]";
const FIELD = "flex min-h-12 items-center justify-between gap-3 rounded-xl border border-line bg-[var(--kit-field)] px-3 py-2";
const QUIET = "tl-btn-quiet !h-10 !rounded-xl";
const DARK = "inline-flex h-10 items-center rounded-xl bg-[var(--kit-dark)] px-4 text-[13px] font-bold text-white hover:opacity-90 disabled:opacity-60";
const box = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

/**
 * A restaurant's till (POS) connection, as the portal redesign draws it
 * (Dec 2026): under the restaurant's own head and tabs, the webhook
 * address, signing secret and key, the events sent; the last 24 hours and
 * the recent deliveries with send again. The restaurant changes keys and
 * the secret in its own portal.
 */
export default async function ConnectionPage({
  params,
  searchParams,
}: {
  params: Promise<{ connection: string }>;
  searchParams?: Promise<{ log?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const { connection: id } = await params;
  const failedOnly = (await searchParams)?.log === "failed";
  let c: PosConnection;
  let eventTypes: string[];

  try {
    c = await api<PosConnection>(`/admin/integrations/connections/${id}`);
    eventTypes = (await api<{ event_types: string[] }>("/admin/integrations")).event_types;
  } catch (error) {
    return <LoadFailure what={t("integrations.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  // The restaurant's head, when the connection names its restaurant.
  const restaurantId = c.branch?.restaurant_id ?? null;
  const [restaurant, overview] = restaurantId
    ? await Promise.all([
        api<Restaurant>(`/admin/restaurants/${restaurantId}`).catch(() => null),
        api<unknown>(`/admin/restaurants/${restaurantId}/overview`)
          .then((x) => (isOverview(x) ? (x as Overview) : null))
          .catch(() => null),
      ])
    : [null, null];
  const reveal = mayRevealPhone((await currentUser())?.permissions ?? null);

  const hidden = (action: string) => (
    <>
      <input type="hidden" name="connection" value={c.id} />
      <input type="hidden" name="action" value={action} />
    </>
  );
  const tag = intlTag(locale);
  const clock = (iso: string | null) => (iso ? new Intl.DateTimeFormat(tag, { hour: "2-digit", minute: "2-digit", hourCycle: "h23", timeZone: BUSINESS_TIME_ZONE }).format(new Date(iso)) : "—");
  const h = c.health;
  const sent = h.succeeded + h.failed + h.dead;
  const deliveredPct = sent === 0 ? null : Math.round((h.succeeded / sent) * 1000) / 10;
  const failedNow = h.failed + h.dead;
  const deliveries = c.deliveries ?? [];
  const failedCount = deliveries.filter((d) => d.status === "failed" || d.status === "dead").length;
  const shown = (failedOnly ? deliveries.filter((d) => d.status === "failed" || d.status === "dead") : deliveries).slice(0, 20);
  const placeholder = c.webhook?.url.endsWith(".invalid/tastylife") ?? false;
  const key = c.keys.find((k) => k.active) ?? null;
  const reach = !c.webhook || placeholder ? null : h.address_switched_off ? "off" : h.last_success_at ? "ok" : "untested";
  const took = (ms: number | null) => (ms === null ? "—" : ms >= 1000 ? `${new Intl.NumberFormat(tag, { maximumFractionDigits: 1 }).format(ms / 1000)} s` : `${ms} ms`);
  const base = `/integrations/${c.id}`;

  return (
    <>
      {restaurant ? (
        <>
          <RestaurantHead restaurant={restaurant} overview={overview} reveal={reveal} t={t} locale={locale} />
          <RestaurantLinks restaurantId={restaurant.id} current="integrations" t={t} />
        </>
      ) : (
        <PageHeader title={<>{c.branch?.restaurant} · {c.branch?.name}</>} breadcrumbs={[{ label: t("integrations.title"), href: "/integrations" }]} />
      )}

      <div className="grid items-start gap-3 lg:grid-cols-2">
        <div className="space-y-3">
          <section className={PANEL} data-testid="till-connection">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="min-w-0 flex-1">
                <h2 className="m-0 text-base font-extrabold">{t("int.title", { branch: c.branch?.name ?? "—" })}</h2>
                <p className="m-0 mt-0.5 text-xs text-ink-muted">{t("int.intro")}</p>
                <p className="m-0 mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                  <span className="font-semibold">{c.provider?.name}</span>
                  {c.environment === "sandbox" && <Pill tone="info">{t("integrations.sandbox")}</Pill>}
                  {c.status !== "active" && <Pill tone="warn">{c.status}</Pill>}
                </p>
              </div>
              {(c.siblings ?? []).length > 1 && (
                <nav aria-label={t("int.branches")} className="tl-seg">
                  {(c.siblings ?? []).map((s) => (
                    <Link key={s.id} href={`/integrations/${s.id}`} aria-current={s.id === c.id ? "page" : undefined}>
                      {s.branch}
                    </Link>
                  ))}
                </nav>
              )}
            </div>

            <DecisionForm id="webhook-form" action={changeConnection} label={t("int.save")} noButton className="mt-4 space-y-3">
              {hidden("webhook")}
              <label className="block text-[13px] font-bold">
                {t("int.address")}
                <span className={`${FIELD} mt-1.5`}>
                  <input
                    name="url"
                    type="url"
                    required
                    defaultValue={placeholder ? "" : (c.webhook?.url ?? "")}
                    placeholder="https://"
                    className="min-w-0 flex-1 bg-transparent font-mono text-[13px] font-normal outline-none"
                  />
                  {reach === "ok" && <Dot className={NOW_PILL.open!}>{t("int.reachable")}</Dot>}
                  {reach === "off" && <Dot className={NOW_PILL.paused!}>{t("int.switchedOff")}</Dot>}
                  {reach === "untested" && <Dot className={NOW_PILL.closed!}>{t("int.notTested")}</Dot>}
                </span>
              </label>
            </DecisionForm>
            {h.disabled_reason && <p className="m-0 mt-1 text-xs text-[var(--k-bad-text)]">{h.disabled_reason}</p>}

            <p className="m-0 mt-3 text-[13px] font-bold">{t("int.secret")}</p>
            <div className={`${FIELD} mt-1.5`}>
              <span className="font-mono text-[13px]">whsec_••••••••••••••••</span>
              {c.webhook && !placeholder ? (
                <DecisionForm action={changeConnection} label={t("int.rotate")} confirm buttonClassName="tl-btn-quiet !h-8 !rounded-[10px] !text-xs" className="space-y-1">
                  {hidden("rotate_secret")}
                </DecisionForm>
              ) : (
                <span className="text-xs text-ink-muted">{t("int.secretHidden")}</span>
              )}
            </div>
            <p className="m-0 mt-1.5 text-xs text-ink-muted">{t("int.secretHelp")} {t("int.rotateHelp")}</p>

            <p className="m-0 mt-3 text-[13px] font-bold">{t("int.key")}</p>
            <div className={`${FIELD} mt-1.5`}>
              {key ? (
                <>
                  <span className="font-mono text-[13px]">
                    {key.prefix}••••••••{key.last_four}
                    <span className="font-sans text-xs text-ink-muted">
                      {" · "}
                      {key.last_used_at ? t("int.keyUsed", { date: shortDateTime(key.last_used_at, locale) }) : t("int.keyUnused")}
                    </span>
                  </span>
                  <DecisionForm action={changeConnection} label={t("int.revoke")} confirm danger buttonClassName="inline-flex h-8 items-center rounded-[10px] bg-[var(--k-bad-bg)] px-3 text-xs font-bold text-[var(--k-bad-text)]" className="space-y-1">
                    {hidden("revoke_key")}
                    <input type="hidden" name="key" value={key.id} />
                  </DecisionForm>
                </>
              ) : (
                <span className="text-[13px] text-ink-muted">{t("int.noKey")}</span>
              )}
            </div>
            <p className="m-0 mt-1.5 text-xs text-ink-muted">{t("int.revokeHelp")}</p>

            <div className="mt-4 flex flex-wrap items-start gap-2">
              {c.webhook && (
                <DecisionForm action={changeConnection} label={t("int.sendTest")} buttonClassName={QUIET} className="space-y-2">
                  {hidden("test")}
                </DecisionForm>
              )}
              <button type="submit" form="webhook-form" className={DARK}>
                {t("int.save")}
              </button>
              <div className="ml-auto">
                {c.status === "active" ? (
                  <DecisionForm action={changeConnection} label={t("int.turnOff")} confirm buttonClassName={QUIET} className="space-y-2">
                    {hidden("disable")}
                  </DecisionForm>
                ) : (
                  <DecisionForm action={changeConnection} label={t("int.turnOn")} confirm buttonClassName={QUIET} className="space-y-2">
                    {hidden("enable")}
                  </DecisionForm>
                )}
              </div>
            </div>
          </section>

          <section className={PANEL}>
            <h2 className="m-0 text-base font-extrabold">{t("int.events")}</h2>
            <div className="mt-2 grid gap-x-6 sm:grid-cols-2">
              {eventTypes.map((type) => (
                <label key={type} className="flex items-center gap-2.5 border-b border-line py-2 text-[13px]">
                  <input
                    type="checkbox"
                    form="webhook-form"
                    name="event_types"
                    value={type}
                    defaultChecked={c.webhook ? c.webhook.event_types.includes(type) : true}
                    className="h-[18px] w-[18px] accent-[#141414]"
                  />
                  <code className="font-mono text-[13px]">{type}</code>
                </label>
              ))}
            </div>
          </section>

          {(c.environment === "sandbox" || c.status !== "removed") && (
            <section className={PANEL}>
              <h2 className="m-0 text-base font-extrabold">{t("int.more")}</h2>
              <div className="mt-3 flex flex-wrap items-end gap-3">
                {c.environment === "sandbox" && (
                  <DecisionForm action={changeConnection} label={t("integrations.simulate")} buttonClassName={QUIET} className="flex items-end gap-2">
                    {hidden("simulate")}
                    <select name="fulfilment" className={box} aria-label={t("integrations.fulfilment")}>
                      <option value="delivery">{t("integrations.deliveryOrder")}</option>
                      <option value="pickup">{t("integrations.pickupOrder")}</option>
                    </select>
                  </DecisionForm>
                )}
                <DecisionForm action={changeConnection} label={t("integrations.remove")} confirm danger>
                  {hidden("remove")}
                </DecisionForm>
              </div>
            </section>
          )}
        </div>

        <div className="space-y-3">
          <section className={`${PANEL} grid gap-4 sm:grid-cols-3`} aria-label={t("page.figures")}>
            <div>
              <p className="m-0 text-[13px] font-semibold text-ink-muted">{t("int.delivered")}</p>
              <p className="m-0 mt-1 text-[26px] font-extrabold leading-tight tracking-[-0.6px] tabular-nums">{deliveredPct === null ? "—" : `${deliveredPct}%`}</p>
              <p className="m-0 mt-0.5 text-xs font-bold text-[var(--k-good-strong)]">
                {(h.retried_ok ?? 0) > 0 ? t("int.retryWorked", { count: h.retried_ok ?? 0 }) : t("int.noRetries")}
              </p>
            </div>
            <div>
              <p className="m-0 text-[13px] font-semibold text-ink-muted">{t("int.average")}</p>
              <p className="m-0 mt-1 text-[26px] font-extrabold leading-tight tracking-[-0.6px] tabular-nums">{h.average_ms == null ? "—" : took(h.average_ms)}</p>
              {h.average_ms != null && (
                <p className={`m-0 mt-0.5 text-xs font-bold ${h.average_ms <= 800 ? "text-[var(--k-good-strong)]" : "text-[var(--k-warn-text)]"}`}>{h.average_ms <= 800 ? t("int.fast") : t("int.slow")}</p>
              )}
            </div>
            <div>
              <p className="m-0 text-[13px] font-semibold text-ink-muted">{t("int.failedNow")}</p>
              <p className={`m-0 mt-1 text-[26px] font-extrabold leading-tight tracking-[-0.6px] tabular-nums ${failedNow > 0 ? "text-[var(--k-bad-text)]" : ""}`}>{failedNow}</p>
              <p className={`m-0 mt-0.5 text-xs font-bold ${h.dead > 0 ? "text-[var(--k-bad-text)]" : h.pending > 0 ? "text-[var(--k-warn-text)]" : "text-[var(--k-good-strong)]"}`}>
                {h.dead > 0 ? t("int.gaveUp", { count: h.dead }) : h.pending > 0 ? t("int.waitingRetry", { count: h.pending }) : t("int.nothingWaiting")}
              </p>
            </div>
          </section>

          <section className={PANEL}>
            <div className="flex items-center justify-between gap-3">
              <h2 className="m-0 text-base font-extrabold">{t("int.recent")}</h2>
              <nav aria-label={t("int.recent")} className="tl-seg">
                <Link href={base} aria-current={!failedOnly ? "page" : undefined}>
                  {t("int.all")}
                </Link>
                <Link href={`${base}?log=failed`} aria-current={failedOnly ? "page" : undefined}>
                  {t("int.failed")} {failedCount}
                </Link>
              </nav>
            </div>
            {shown.length === 0 ? (
              <p className="m-0 mt-4 text-[13px] text-ink-muted">{failedOnly ? t("int.noFailed") : t("int.noDeliveries")}</p>
            ) : (
              <div className="-mx-[18px] mt-3 overflow-x-auto">
                <table className="w-full text-[13px]">
                  <thead>
                    <tr className="border-b border-line text-left text-xs text-ink-muted">
                      <th className="py-2 pl-[18px] pr-3 font-semibold">{t("int.colTime")}</th>
                      <th className="py-2 pr-3 font-semibold">{t("int.colEvent")}</th>
                      <th className="py-2 pr-3 font-semibold">{t("int.colOrder")}</th>
                      <th className="py-2 pr-3 font-semibold">{t("int.colReply")}</th>
                      <th className="py-2 pr-3 font-semibold">{t("int.colTook")}</th>
                      <th className="py-2 pr-[18px]" />
                    </tr>
                  </thead>
                  <tbody>
                    {shown.map((d) => {
                      const bad = d.status === "failed" || d.status === "dead";
                      return (
                        <tr key={d.id} className="border-b border-line align-middle last:border-b-0">
                          <td className="py-2.5 pl-[18px] pr-3 tabular-nums">{clock(d.delivered_at ?? d.created_at)}</td>
                          <td className="py-2.5 pr-3 font-mono">{d.event_type}</td>
                          <td className="py-2.5 pr-3">{d.order_reference ?? "—"}</td>
                          <td className="py-2.5 pr-3">
                            {d.response_code !== null ? (
                              <Dot className={d.response_code < 300 ? NOW_PILL.open! : NOW_PILL.paused!}>{d.response_code}</Dot>
                            ) : d.status === "pending" ? (
                              <Dot className={NOW_PILL.closed!}>{t("partners.delivery.pending")}</Dot>
                            ) : (
                              <Dot className={NOW_PILL.paused!}>{t("partners.delivery.failed")}</Dot>
                            )}
                            {bad && d.error && <span className="mt-0.5 block max-w-56 truncate text-xs text-[var(--k-bad-text)]" title={d.error}>{d.error}</span>}
                          </td>
                          <td className="py-2.5 pr-3 tabular-nums">{took(d.duration_ms)}</td>
                          <td className="py-2.5 pr-[18px] text-right">
                            {bad && (
                              <DecisionForm action={changeConnection} label={t("int.resend")} buttonClassName={QUIET} className="inline-block">
                                {hidden("resend")}
                                <input type="hidden" name="delivery" value={d.id} />
                              </DecisionForm>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
            <p className="m-0 mt-3 text-xs text-ink-muted">
              {t("int.retryNote", { count: c.max_attempts ?? 10 })} {t("int.timesShown")}.
            </p>
          </section>

      {(c.menu_imports ?? []).length > 0 && (
        <section className={PANEL}>
          <h2 className="m-0 text-base font-extrabold">{t("integrations.menuImports")}</h2>
          <ul className="space-y-1 text-sm">
            {(c.menu_imports ?? []).map((m) => (
              <li key={m.id}>
                <Pill tone={m.status === "succeeded" ? "good" : m.status === "failed" ? "bad" : "info"}>{m.status}</Pill>{" "}
                {m.dry_run && <Pill tone="neutral">{t("integrations.dryRun")}</Pill>} {shortDateTime(m.created_at, locale)}{" "}
                <span className="text-xs text-black/60">
                  {Object.entries(m.summary ?? {})
                    .filter(([k]) => k !== "applied")
                    .map(([k, v]) => `${k}: ${String(v)}`)
                    .join(", ")}
                </span>
              </li>
            ))}
          </ul>
        </section>
      )}

        </div>
      </div>
    </>
  );
}
