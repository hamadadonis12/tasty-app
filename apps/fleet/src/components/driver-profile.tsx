import Link from "next/link";

import { DriverActions, HandInButton, SendPaper } from "@/components/driver-actions";
import { clock, initials, intlTag, money, shortDate } from "@/lib/format";
import type { MessageKey, Translate } from "@/lib/i18n/messages";
import type { DriverProfile } from "@/lib/types";

/**
 * One driver: figures, the week, papers, cash, shifts and what the company
 * can do. Beside the list on the Drivers page (compact), and on its own page.
 */
export function DriverProfileView({ profile, t, locale, tz, compact = false }: { profile: DriverProfile; t: Translate; locale: string; tz: string; compact?: boolean }) {
  const max = Math.max(1, ...profile.last_7_days.map((d) => d.deliveries));
  const limit = profile.cash.limit;
  const heldPct = limit.limit_minor ? Math.min(100, Math.round((limit.held_minor * 100) / limit.limit_minor)) : 0;
  const vehicle = profile.vehicle?.type ? t(`drivers.vehicle.${profile.vehicle.type}` as MessageKey) : "";

  return (
    <>
      <div className="flex items-center gap-3">
        <div className="avatar h-[52px] w-[52px] bg-avatar text-[15px]">{initials(profile.name)}</div>
        <div className="min-w-0 flex-1">
          <div className="display truncate text-[20px] text-strong">{profile.name}</div>
          <div className="truncate text-[13px] text-ink-2">{[vehicle, profile.vehicle?.plate, profile.vehicle?.model].filter(Boolean).join(" · ")}</div>
        </div>
      </div>

      {profile.paused_reason && <p className="notice notice-error m-0">{t("drivers.pausedBecause", { reason: profile.paused_reason })}</p>}

      <div className="grid grid-cols-3 gap-2 text-center">
        <Figure value={profile.on_time_percent === null ? "–" : `${profile.on_time_percent}%`} label={t("drivers.onTime30")} />
        <Figure value={profile.acceptance_percent === null ? "–" : `${profile.acceptance_percent}%`} label={t("drivers.acceptance")} />
        <Figure value={profile.rating === null ? "–" : profile.rating.toFixed(1)} label={t("drivers.rating")} />
      </div>

      <div>
        <h3 className="m-0 mb-3 text-[13px] font-medium text-ink-2">{t("drivers.week")}</h3>
        <div className="flex h-[96px] items-end gap-2" role="img" aria-label={profile.last_7_days.map((d) => `${d.date}: ${d.deliveries}`).join(", ")}>
          {profile.last_7_days.map((d, i) => (
            <div key={d.date} className="flex flex-1 flex-col items-center gap-1.5">
              <span className="num text-[11px] text-ink-3">{d.deliveries}</span>
              <span
                className="w-full rounded-md"
                style={{
                  height: `${Math.max(4, (d.deliveries / max) * 64)}px`,
                  background: i === profile.last_7_days.length - 1 ? "var(--saffron)" : "var(--bar)",
                }}
              />
              <span className="text-[11px] text-ink-3">
                {new Intl.DateTimeFormat(intlTag(locale), { weekday: "narrow", timeZone: "UTC" }).format(new Date(`${d.date}T12:00:00Z`))}
              </span>
            </div>
          ))}
        </div>
      </div>

      <div>
        <h3 className="m-0 mb-2 text-[13px] font-medium text-ink-2">{t("drivers.papersTitle")}</h3>
        {profile.papers.length === 0 ? (
          <p className="m-0 text-[13px] text-ink-3">{t("drivers.noPapers")}</p>
        ) : (
          <ul className="m-0 flex list-none flex-col gap-2 p-0 text-[13px]">
            {profile.papers.map((p) => {
              const expired = p.days_left !== null && p.days_left < 0;
              const soon = p.days_left !== null && p.days_left <= 30;
              return (
                <li key={p.type} className="flex items-center gap-2.5">
                  <span className="dot" style={{ background: expired ? "var(--tomato)" : soon ? "var(--amber)" : "var(--mint)" }} />
                  <span className="flex-1 capitalize">{p.type.replace(/_/g, " ")}</span>
                  <span className="num text-ink-3">
                    {p.expires_on === null
                      ? ""
                      : expired
                        ? t("drivers.expiredOn")
                        : soon
                          ? t("drivers.expiresIn", { count: p.days_left ?? 0 })
                          : t("drivers.expiresOn", { date: shortDate(`${p.expires_on}T12:00:00Z`, locale, "UTC") })}
                    {p.renewal_pending ? ` · ${t("drivers.renewalPending")}` : ""}
                  </span>
                </li>
              );
            })}
          </ul>
        )}
      </div>

      <div className="well flex flex-col gap-2.5 p-4">
        <div className="flex items-baseline justify-between">
          <span className="text-[13px] text-ink-2">{t("drivers.cashTitle")}</span>
          {limit.limit_minor !== null && (
            <span className="num text-xs text-ink-3">{t("drivers.cashLimit", { amount: money(limit.limit_minor, limit.currency) })}</span>
          )}
        </div>
        <div className="display num text-[24px]" style={{ color: limit.level === "over" ? "var(--tomato)" : "var(--strong)" }}>
          {money(limit.held_minor, limit.currency)}
        </div>
        {limit.limit_minor !== null && (
          <div className="h-1.5 overflow-hidden rounded-full bg-track">
            <div
              className="h-full rounded-full"
              style={{
                width: `${heldPct}%`,
                background: limit.level === "over" ? "var(--tomato)" : limit.level === "warning" ? "var(--amber)" : "var(--mint)",
              }}
            />
          </div>
        )}
        {limit.level === "over" && <p className="m-0 text-xs text-[var(--tomato-text)]">{t("drivers.cashOver")}</p>}
        {profile.cash.held.length > 0 && <HandInButton driverId={profile.driver_id} name={profile.name ?? ""} held={profile.cash.held} />}
      </div>

      <div>
        <h3 className="m-0 mb-2 text-[13px] font-medium text-ink-2">{t("drivers.nextShifts")}</h3>
        {profile.next_shifts.length === 0 ? (
          <p className="m-0 text-[13px] text-ink-3">{t("drivers.noShifts")}</p>
        ) : (
          <ul className="num m-0 flex list-none flex-col gap-1.5 p-0 text-[13px]">
            {profile.next_shifts.map((s) => (
              <li key={s.id}>
                {shortDate(s.starts_at, locale, tz)} · {clock(s.starts_at, tz)}–{clock(s.ends_at, tz)}
              </li>
            ))}
          </ul>
        )}
      </div>

      <SendPaper driverId={profile.driver_id} />

      {compact && (
        <Link href={`/drivers/${profile.driver_id}`} className="btn justify-center">
          {t("drivers.openPage")}
        </Link>
      )}

      <DriverActions driverId={profile.driver_id} name={profile.name ?? ""} phone={profile.phone} paused={profile.status === "paused"} />

      {profile.joined_at && <p className="m-0 text-xs text-ink-3">{t("drivers.joined", { date: shortDate(profile.joined_at, locale, tz) })}</p>}
    </>
  );
}

function Figure({ value, label }: { value: string; label: string }) {
  return (
    <div className="well px-2 py-3">
      <div className="display num text-[20px] text-strong">{value}</div>
      <div className="mt-0.5 text-[11px] leading-tight text-ink-3">{label}</div>
    </div>
  );
}
