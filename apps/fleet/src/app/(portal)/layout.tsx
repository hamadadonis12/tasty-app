import { Rail } from "@/components/rail";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";

/** Every page of the portal: the rail on the left, the page beside it. */
export default async function PortalLayout({ children }: { children: React.ReactNode }) {
  const me = await currentFleet();
  const t = await getT();
  const locale = await getLocale();

  return (
    <div className="shell">
      <Rail
        fleetName={me.fleet.name}
        userName={me.user.name ?? ""}
        roleLabel={me.role === "owner" ? t("role.owner") : t("role.dispatcher")}
        isOwner={me.role === "owner"}
        drivers={me.fleet.drivers}
        locale={locale}
      />
      <div className="min-w-0 flex-1">{children}</div>
    </div>
  );
}
