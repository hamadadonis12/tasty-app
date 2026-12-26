import { PortalFrame } from "@/components/topbar";
import { api } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";
import type { Sidebar } from "@/lib/types";

/** Every page of the portal: the side bar, the top bar, the page under it (portal redesign, Dec 2026). */
export default async function PortalLayout({ children }: { children: React.ReactNode }) {
  const me = await currentFleet();
  const t = await getT();
  const locale = await getLocale();
  const sidebar = await api<Sidebar>("/fleet/sidebar").catch(() => null);
  const timezone = me.city.timezone ?? "Africa/Kinshasa";

  return (
    <PortalFrame
      fleetName={me.fleet.name}
      timezone={timezone}
      initialSidebar={sidebar}
      rail={{
        fleetName: me.fleet.name,
        cityName: me.city.name,
        timezone,
        userName: me.user.name ?? "",
        roleLabel: t(`role.${me.role}`),
        role: me.role,
        locale,
      }}
    >
      {children}
    </PortalFrame>
  );
}
