import type { Metadata } from "next";
import { redirect } from "next/navigation";

import { Avatar, PageHead, Pill } from "@/components/kit";
import { EditMember, InvitePersonButton } from "@/components/team-tools";
import { api } from "@/lib/api";
import { minutesSince, shortDate } from "@/lib/format";
import { LOCALE_NAMES } from "@/lib/i18n/messages";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";
import type { Member } from "@/lib/types";

export const metadata: Metadata = { title: "Team" };

/** Team of the approved design (owners only): the people who use this portal, and the company's details. */
export default async function TeamPage() {
  const me = await currentFleet();
  if (me.role !== "owner") redirect("/");

  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";
  const members = await api<Member[]>("/fleet/members");
  const tone = { owner: "ink", dispatcher: "blue", accountant: "amber" } as const;
  const lastActive = (iso: string | null) => {
    if (!iso) return t("team.neverSignedIn");
    const minutes = minutesSince(iso);
    if (minutes < 5) return t("team.activeNow");
    if (minutes < 60) return t("team.activeMinutes", { count: minutes });
    if (minutes < 60 * 24) return t("team.activeHours", { count: Math.round(minutes / 60) });
    return t("team.activeOn", { date: shortDate(iso, locale, tz) });
  };

  return (
    <main className="main">
      <PageHead title={t("team.title")} intro={t("team.introShort")}>
        <InvitePersonButton />
      </PageHead>
      <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)]">
        <section className="panel panel-pad">
          <h2 className="panel-title mb-1">{t("team.people")}</h2>
          {members.map((m) => (
            <div key={m.id} className="flex flex-wrap items-center gap-3 border-t border-[var(--kit-row)] py-3 first:border-t-0">
              <Avatar name={m.name} size={32} />
              <span className="min-w-0 flex-1">
                <span className="block truncate text-[13px] font-bold text-[var(--strong)]">
                  {m.name}
                  {m.email === me.user.email ? ` · ${t("team.you")}` : ""}
                </span>
                <span className="block truncate text-[12px] text-[var(--kit-muted)]">{m.last_login_at ? lastActive(m.last_login_at) : t("team.invitedNotYet")}</span>
              </span>
              <Pill tone={tone[m.role]}>{t(`role.${m.role}`)}</Pill>
              <span className="w-[170px] truncate text-[12px] text-[var(--kit-muted)] max-md:hidden">{t(`team.scopeShort.${m.role}`)}</span>
              <EditMember id={m.id} name={m.name ?? m.email ?? ""} role={m.role} isMe={m.email === me.user.email} />
            </div>
          ))}
        </section>
        <section className="panel panel-pad">
          <h2 className="panel-title mb-1">{t("team.company")}</h2>
          <div className="kv">
            <span>{t("team.companyName")}</span>
            <span>{me.fleet.name}</span>
          </div>
          <div className="kv">
            <span>{t("team.city")}</span>
            <span>{me.city.name ?? "—"}</span>
          </div>
          <div className="kv">
            <span>{t("team.contact")}</span>
            <span>{[me.fleet.contact_name, me.fleet.contact_phone].filter(Boolean).join(" · ") || "—"}</span>
          </div>
          <div className="kv">
            <span>{t("team.partnerSince")}</span>
            <span>{me.fleet.since ? shortDate(me.fleet.since, locale, tz) : "—"}</span>
          </div>
          <div className="kv">
            <span>{t("team.drivers")}</span>
            <span>{me.fleet.drivers}</span>
          </div>
          <div className="kv">
            <span>{t("team.tastylifeContact")}</span>
            <span>{me.city.support_phone ? <a href={`tel:${me.city.support_phone}`}>{me.city.support_phone}</a> : "—"}</span>
          </div>
          <div className="mt-3 flex flex-wrap gap-2">
            <span className="btn-quiet">{t("team.languageChip", { language: LOCALE_NAMES[locale] })}</span>
            <span className="btn-quiet">{me.user.two_factor ? t("team.twoStepOn") : t("team.twoStepOff")}</span>
          </div>
        </section>
      </div>
    </main>
  );
}
