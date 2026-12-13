import { redirect } from "next/navigation";

import { ApiError } from "@/lib/api";
import { ErrorPanel } from "@/components/ui";
import { AppShell, type ShellGroup } from "@/components/app-shell";
import { BranchSelector } from "@/components/branch-selector";
import type { IconName } from "@/components/icons";
import { LanguageSwitcher } from "@/components/language-switcher";
import { LiveOrderAlerts } from "@/components/live-order-alerts";
import { UserMenu } from "@/components/menus";
import { OwnerNotifications } from "@/components/owner-notifications";
import { SoundToggle } from "@/components/sound-toggle";
import { SignOutButton } from "@/components/sign-out-button";
import { myPermissions, myProfile, ownedRestaurants, requireSession, selectedBranch } from "@/lib/session";
import { getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

type NavItem = { href: string; label: MessageKey; icon: IconName; needs: readonly string[] };

/**
 * Each page, the permissions that make it useful (audit OP-06), and the area
 * of the menu it sits in.
 */
const NAV: { group: MessageKey | null; items: NavItem[] }[] = [
  {
    group: "group.service",
    items: [
      { href: "/", label: "nav.dashboard", icon: "home", needs: [] },
      { href: "/orders", label: "nav.orders", icon: "orders", needs: ["owner.order.view"] },
    ],
  },
  {
    group: "group.menu",
    items: [
      { href: "/menu", label: "nav.menu", icon: "menu", needs: ["owner.menu.manage", "owner.inventory.manage"] },
      // Several menus and which branch sells which (restaurant ops, item 4).
      { href: "/menus", label: "nav.menus", icon: "list", needs: ["owner.menu.manage"] },
      // Many dishes at once, offers, reviews (restaurant portal, advanced pages).
      { href: "/menu-table", label: "nav.menuTable", icon: "list", needs: ["owner.menu.manage", "owner.inventory.manage"] },
      { href: "/offers", label: "nav.offers", icon: "tag", needs: ["owner.menu.manage"] },
      { href: "/reviews", label: "nav.reviews", icon: "message", needs: ["owner.report.view", "owner.menu.manage"] },
      { href: "/menu-extras", label: "nav.menuExtras", icon: "extras", needs: ["owner.menu.manage"] },
      { href: "/hours", label: "nav.hours", icon: "clock", needs: ["owner.hours.manage"] },
      { href: "/listing", label: "nav.listing", icon: "store", needs: ["owner.menu.manage"] },
    ],
  },
  {
    group: "group.business",
    items: [
      { href: "/reports", label: "nav.reports", icon: "chart", needs: ["owner.report.view"] },
      { href: "/money", label: "nav.money", icon: "wallet", needs: ["owner.finance.view"] },
    ],
  },
  {
    group: "group.settings",
    items: [
      { href: "/staff", label: "nav.staff", icon: "users", needs: ["owner.staff.manage"] },
      // POS connection (docs/integrations/pos-api.md).
      { href: "/integrations", label: "nav.integrations", icon: "plug", needs: ["owner.staff.manage"] },
      // Profile, branches and going live (audit G-120). Owners only.
      { href: "/setup", label: "nav.setup", icon: "settings", needs: ["owner.staff.manage"] },
      // Papers, contract and payout account (close-out A5). Owners only.
      { href: "/compliance", label: "nav.compliance", icon: "shield", needs: ["owner.staff.manage"] },
      // Two-step sign-in (tracker G-69). Everyone.
      { href: "/account", label: "nav.account", icon: "user", needs: [] },
    ],
  },
];

/**
 * The portal shell: which branch is on screen, the menu, and the live order
 * alerts.
 *
 * The branch selector is global on purpose. Every page below is scoped to one
 * branch, and a kitchen with two sites needs to know which one it is looking at
 * without reading the content to work it out.
 */
export default async function PortalLayout({ children }: { children: React.ReactNode }) {
  await requireSession();
  const t = await getT();

  let restaurants;

  try {
    restaurants = await ownedRestaurants();
  } catch (error) {
    if (error instanceof ApiError && error.endsSession) redirect("/login");

    return (
      <main className="mx-auto max-w-2xl p-6">
        <ErrorPanel
          title={t("shell.loadRestaurantsFailed")}
          detail={error instanceof ApiError ? error.message : t("common.unknownError")}
        />
      </main>
    );
  }

  const branch = await selectedBranch(restaurants);
  const permissions = await myPermissions();
  const profile = await myProfile();
  const allowed = (item: NavItem) =>
    permissions === null || item.needs.length === 0 || item.needs.some((p) => permissions.includes(p));
  const groups: ShellGroup[] = NAV.map((section) => ({
    label: section.group ? t(section.group) : null,
    items: section.items.filter(allowed).map((item) => ({ href: item.href, label: t(item.label), icon: item.icon })),
  })).filter((group) => group.items.length > 0);
  const branches = restaurants.flatMap((r) =>
    r.branches.map((b) => ({ ...b, restaurant: r.name })),
  );
  const restaurantNames = restaurants.map((r) => r.name).join(", ");

  return (
    <AppShell
      brandName="TastyLife"
      brandDetail={t("login.portal")}
      groups={groups}
      topLeft={
        <div className="flex min-w-0 flex-1 items-center gap-3">
          <BranchSelector branches={branches} selected={branch.id} />
          <span className="hidden truncate text-sm text-black/60 lg:inline">{restaurantNames}</span>
        </div>
      }
      topRight={
        <>
          <SoundToggle />
          <OwnerNotifications />
          <UserMenu
            name={profile?.name || restaurantNames}
            detail={profile?.role || undefined}
            links={[{ href: "/account", label: t("nav.account"), icon: "user" }]}
          >
            <LanguageSwitcher />
            <SignOutButton />
          </UserMenu>
        </>
      }
      below={<LiveOrderAlerts />}
    >
      {children}
    </AppShell>
  );
}
