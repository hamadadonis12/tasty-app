import { ActionForm } from "@/components/action-form";
import { DecisionForm } from "@/components/decision-form";
import { PanelButton } from "@/components/panel-button";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Card, Empty, Pill, Who } from "@/components/ui";
import { ApiError, api, shortDateTime } from "@/lib/api";
import type { Locale } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { deleteRole, inviteAdministrator, saveRole, setActive, updateAccess } from "@/lib/team-actions";
import type { TeamCatalogue, TeamCity, TeamMember, TeamRole } from "@/lib/team-types";
import { resendInvitation } from "@/lib/invitation-actions";

export const dynamic = "force-dynamic";

type T = Awaited<ReturnType<typeof getT>>;

const box = "mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm";

/**
 * The team (tracker B1): who the administrators are, what each may do and
 * where, and the roles. Invite someone with their roles and cities, change
 * them, stop or restart an account, and make the team's own roles from a
 * checklist of plain descriptions.
 *
 * The API decides every rule and says why when it refuses: nobody gives a
 * permission they do not hold, someone limited to cities gives only those,
 * and the last Super admin always stays. Every change is in the audit log.
 */
export default async function TeamPage() {
  const t = await getT();
  const locale = await getLocale();
  let members: TeamMember[];
  let catalogue: TeamCatalogue;

  try {
    [members, catalogue] = await Promise.all([api<TeamMember[]>("/admin/team"), api<TeamCatalogue>("/admin/team/roles")]);
  } catch (error) {
    return <LoadFailure what={t("team.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader
        title={t("team.title")}
        description={t("team.intro")}
        actions={
          <>
            <PanelButton quiet label={t("team.newRoleTitle")} title={t("team.newRoleTitle")}>
              <RoleEditor role={null} catalogue={catalogue} t={t} />
            </PanelButton>
            <PanelButton label={t("team.inviteTitle")} title={t("team.inviteTitle")} detail={t("team.inviteIntro")}>
        <DecisionForm action={inviteAdministrator} label={t("team.invite")} className="space-y-3">
          <div className="grid gap-3 sm:grid-cols-2">
            <label className="text-sm">
              {t("accounts.name")}
              <input name="name" required maxLength={120} className={box} />
            </label>
            <label className="text-sm">
              {t("src_c_owner_invite.email")}
              <input name="email" type="email" required maxLength={190} className={box} />
            </label>
          </div>
          <RolePicker roles={catalogue.roles} chosen={[]} t={t} />
          <CityPicker cities={catalogue.cities} chosen={[]} limited={catalogue.limited_to_cities} t={t} />
        </DecisionForm>
            </PanelButton>
          </>
        }
      />

      <Card title={t("team.membersTitle")}>
        {members.length === 0 ? (
          <Empty title={t("team.noMembers")} />
        ) : (
          <ul className="divide-y divide-black/10">
            {members.map((member) => (
              <Member key={member.id} member={member} catalogue={catalogue} locale={locale} t={t} />
            ))}
          </ul>
        )}
      </Card>

      <Card title={t("team.rolesTitle")}>
        <p className="mb-3 text-sm text-black/65">{t("team.rolesIntro")}</p>
        <ul className="space-y-4">
          {catalogue.roles.map((role) => (
            <RoleRow key={role.id} role={role} catalogue={catalogue} t={t} />
          ))}
        </ul>
      </Card>

    </>
  );
}

function Member({ member, catalogue, locale, t }: { member: TeamMember; catalogue: TeamCatalogue; locale: Locale; t: T }) {
  return (
    <li className="space-y-2 py-3 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <Who name={member.name} size={30} />
        {member.is_you && <Pill tone="info">{t("team.you")}</Pill>}
        <span className="text-black/65">{member.email ?? "—"}</span>
        {member.suspended && <Pill tone="bad">{t("team.deactivatedPill")}</Pill>}
        <Pill tone={member.two_factor_enabled ? "good" : "bad"}>{t(member.two_factor_enabled ? "team.twoFactorOn" : "team.twoFactorOff")}</Pill>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        {member.roles.length === 0 ? (
          <span className="text-amber-800">{t("team.noRole")}</span>
        ) : (
          member.roles.map((role) => <Pill key={role.id}>{role.name}</Pill>)
        )}
        <span className="text-black/65">
          {member.cities.length === 0 ? t("team.allCities") : t("team.onlyCities", { cities: member.cities.map((c) => c.name).join(", ") })}
        </span>
        <span className="text-black/65">
          {member.last_sign_in_at
            ? t("team.lastSignIn", { when: shortDateTime(member.last_sign_in_at, locale) })
            : t("team.neverSignedIn")}
        </span>
      </div>
      {/* Lost or expired invitation (staging report, finding 2). */}
      {!member.last_sign_in_at && !member.suspended && !member.is_you && (
        <ActionForm action={resendInvitation} submitLabel={t("invite.resend")} tone="quiet" className="flex flex-wrap items-center gap-2 text-sm">
          <input type="hidden" name="user" value={member.id} />
          <input type="hidden" name="name" value={member.name} />
          <input type="hidden" name="back" value="/team" />
        </ActionForm>
      )}

      <details>
        <summary className="cursor-pointer text-primary">{t("team.changeAccess")}</summary>
        <DecisionForm action={updateAccess} label={t("team.saveAccess")} className="mt-2 space-y-3">
          <input type="hidden" name="user" value={member.id} />
          <RolePicker roles={catalogue.roles} chosen={member.roles.map((r) => r.id)} t={t} />
          <CityPicker cities={catalogue.cities} chosen={member.cities.map((c) => c.id)} limited={catalogue.limited_to_cities} t={t} />
        </DecisionForm>
      </details>

      {!member.is_you && (
        <details>
          <summary className="cursor-pointer text-primary">{t(member.suspended ? "team.reactivate" : "team.deactivate")}</summary>
          <p className="mt-1 text-black/65">{t(member.suspended ? "team.reactivateHint" : "team.deactivateHint")}</p>
          <DecisionForm
            action={setActive}
            label={t(member.suspended ? "team.reactivate" : "team.deactivate")}
            confirm
            danger={!member.suspended}
            className="mt-2 flex flex-wrap items-end gap-2"
          >
            <input type="hidden" name="user" value={member.id} />
            <input type="hidden" name="action" value={member.suspended ? "reactivate" : "deactivate"} />
            <input name="reason" required minLength={3} maxLength={500} placeholder={t("src_c_delivery_controls.recorded_in_the_audit_trail")} className="min-w-48 flex-1 rounded-xl border border-black/15 bg-white px-3 py-2" />
          </DecisionForm>
        </details>
      )}
    </li>
  );
}

function RolePicker({ roles, chosen, t }: { roles: TeamRole[]; chosen: string[]; t: T }) {
  return (
    <fieldset className="text-sm">
      <legend className="font-medium">{t("team.roles")}</legend>
      <div className="mt-1 grid gap-1 sm:grid-cols-2">
        {roles.map((role) => (
          <label key={role.id} className="flex items-start gap-2">
            <input type="checkbox" name="roles" value={role.id} defaultChecked={chosen.includes(role.id)} className="mt-1" />
            <span>
              {role.name}
              {role.description && <span className="block text-xs text-black/65">{role.description}</span>}
            </span>
          </label>
        ))}
      </div>
    </fieldset>
  );
}

function CityPicker({ cities, chosen, limited, t }: { cities: TeamCity[]; chosen: string[]; limited: boolean; t: T }) {
  return (
    <fieldset className="text-sm">
      <legend className="font-medium">{t("team.cities")}</legend>
      <p className="text-xs text-black/65">{t(limited ? "team.citiesLimitedHint" : "team.citiesHint")}</p>
      <div className="mt-1 flex flex-wrap gap-3">
        {cities.map((city) => (
          <label key={city.id} className="flex items-center gap-2">
            <input type="checkbox" name="cities" value={city.id} defaultChecked={chosen.includes(city.id)} />
            {city.name}
          </label>
        ))}
      </div>
    </fieldset>
  );
}

function RoleRow({ role, catalogue, t }: { role: TeamRole; catalogue: TeamCatalogue; t: T }) {
  const describe = new Map(catalogue.areas.flatMap((area) => area.permissions.map((p) => [p.name, p.description] as const)));

  return (
    <li className="space-y-1 border-b border-black/10 pb-3 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <span className="font-medium">{role.name}</span>
        <Pill tone={role.system ? "info" : undefined}>{t(role.system ? "team.readyMade" : "team.teamsOwn")}</Pill>
        <span className="text-black/65">{t("team.members", { count: role.members })}</span>
      </div>
      {role.description && <p className="text-black/65">{role.description}</p>}
      <details>
        <summary className="cursor-pointer text-primary">{t("team.whatItAllows", { count: role.permissions.length })}</summary>
        <ul className="mt-1 list-disc pl-5">
          {role.permissions.map((name) => (
            <li key={name}>{describe.get(name) ?? name}</li>
          ))}
        </ul>
      </details>
      {!role.system && (
        <>
          <details>
            <summary className="cursor-pointer text-primary">{t("team.editRole")}</summary>
            <RoleEditor role={role} catalogue={catalogue} t={t} />
          </details>
          <DecisionForm action={deleteRole} label={t("team.deleteRole")} confirm danger className="mt-1">
            <input type="hidden" name="role" value={role.id} />
          </DecisionForm>
        </>
      )}
    </li>
  );
}

/** The permission checklist, grouped by area. A permission the reader does not hold cannot be ticked. */
function RoleEditor({ role, catalogue, t }: { role: TeamRole | null; catalogue: TeamCatalogue; t: T }) {
  return (
    <DecisionForm action={saveRole} label={t(role ? "team.saveRole" : "team.createRole")} className="mt-2 space-y-3">
      {role && <input type="hidden" name="role" value={role.id} />}
      <div className="grid gap-3 sm:grid-cols-2">
        <label className="text-sm">
          {t("team.roleName")}
          <input name="name" required minLength={2} maxLength={120} defaultValue={role?.name ?? ""} className={box} />
        </label>
        <label className="text-sm">
          {t("team.roleDescription")}
          <input name="description" maxLength={500} defaultValue={role?.description ?? ""} className={box} />
        </label>
      </div>
      {catalogue.areas.map((area) => (
        <fieldset key={area.area} className="text-sm">
          <legend className="font-medium">{t(`team.area.${area.area}` as MessageKey)}</legend>
          <div className="mt-1 grid gap-1 sm:grid-cols-2">
            {area.permissions.map((permission) => (
              <label key={permission.name} className={`flex items-start gap-2 ${permission.grantable ? "" : "text-black/45"}`}>
                <input
                  type="checkbox"
                  name="permissions"
                  value={permission.name}
                  defaultChecked={role?.permissions.includes(permission.name) ?? false}
                  disabled={!permission.grantable}
                  className="mt-1"
                />
                <span>
                  {permission.description}
                  {!permission.grantable && <span className="block text-xs">{t("team.notYours")}</span>}
                </span>
              </label>
            ))}
          </div>
        </fieldset>
      ))}
    </DecisionForm>
  );
}
