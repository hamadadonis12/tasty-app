import type { Metadata } from "next";
import { redirect } from "next/navigation";

import { AddMemberForm, RemoveMember } from "@/components/team-tools";
import { api } from "@/lib/api";
import { initials, shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";
import type { Member } from "@/lib/types";

export const metadata: Metadata = { title: "Team" };

/** Who can use the portal (owners only). */
export default async function TeamPage() {
  const me = await currentFleet();
  if (me.role !== "owner") redirect("/");

  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";
  const members = await api<Member[]>("/fleet/members");

  return (
    <div className="page flex flex-col gap-6">
      <div>
        <h1 className="display m-0 text-[30px] text-strong">{t("team.title")}</h1>
        <p className="mt-2 mb-0 max-w-[68ch] text-[14px] leading-relaxed text-ink-2">{t("team.intro")}</p>
      </div>
      <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
        <section className="card overflow-hidden">
          <div className="table-wrap">
            <table className="table" style={{ minWidth: 560 }}>
              <thead>
                <tr>
                  <th scope="col">{t("team.colName")}</th>
                  <th scope="col">{t("team.colRole")}</th>
                  <th scope="col">{t("team.colLast")}</th>
                  <th scope="col" />
                </tr>
              </thead>
              <tbody>
                {members.map((m) => {
                  const isMe = m.email === me.user.email;
                  return (
                    <tr key={m.id}>
                      <td>
                        <span className="flex items-center gap-3">
                          <span className="avatar h-8 w-8">{initials(m.name)}</span>
                          <span>
                            <span className="block font-semibold text-strong">
                              {m.name} {isMe && <span className="text-xs font-normal text-ink-3">({t("team.you")})</span>}
                            </span>
                            <span className="block text-xs text-ink-3">{m.email}</span>
                          </span>
                        </span>
                      </td>
                      <td>
                        <span className={`badge ${m.role === "owner" ? "badge-saffron" : "badge-grey"}`}>
                          {m.role === "owner" ? t("role.owner") : t("role.dispatcher")}
                        </span>
                      </td>
                      <td className="num text-ink-2">{m.last_login_at ? shortDate(m.last_login_at, locale, tz) : t("team.never")}</td>
                      <td className="text-right">{!isMe && <RemoveMember id={m.id} name={m.name ?? ""} />}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </section>
        <section className="card p-5" aria-labelledby="add-title">
          <h2 id="add-title" className="display m-0 mb-4 text-[17px] text-strong">
            {t("team.add")}
          </h2>
          <AddMemberForm />
        </section>
      </div>
    </div>
  );
}
