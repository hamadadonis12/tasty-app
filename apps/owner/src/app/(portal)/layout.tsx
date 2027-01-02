import { redirect } from "next/navigation";

import { ApiError, api } from "@/lib/api";
import { ErrorPanel } from "@/components/ui";
import { AppShell, type ShellGroup } from "@/components/app-shell";
import { BranchSelector } from "@/components/branch-selector";
import type { IconName } from "@/components/icons";
import { LanguageSwitcher } from "@/components/language-switcher";
import { ThemeSwitcher } from "@/components/theme-switcher";
import { LiveOrderAlerts } from "@/components/live-order-alerts";
import { UserMenu } from "@/components/menus";
import { OwnerNotifications } from "@/components/owner-notifications";
import { SoundToggle } from "@/components/sound-toggle";
import { SignOutButton } from "@/components/sign-out-button";
import { myPermissions, myProfile, ownedRestaurants, requireSession, selectedBranch } from "@/lib/session";
import { getLocale, getT } from "@/lib/i18n/server";
import type { Hours } from "@/lib/types";
import { StoreStatus } from "@/components/store-status";
import type { MessageKey } from "@/lib/i18n/translate";

type NavItem = { href: string; label: MessageKey; icon: IconName; needs: readonly string[]; also?: string[] };

/**
 * Each page, the permissions that make it useful (audit OP-06), and the area
 * of the rail it sits in (portal design 2026): Service is what the kitchen
 * uses all day, Business the money and numbers, Settings the rest. The menu's
 * own pages (menus, the table, extras) are tabs on the Menu page.
 */
const NAV: { group: MessageKey | null; items: NavItem[] }[] = [
  {
    group: "group.today",
    items: [
      { href: "/", label: "nav.dashboard", icon: "home", needs: [] },
      { href: "/orders", label: "nav.orders", icon: "orders", needs: ["owner.order.view"] },
      {
        href: "/menu",
        label: "nav.menu",
        icon: "menu",
        needs: ["owner.menu.manage", "owner.inventory.manage"],
        also: ["/menus", "/menu-table", "/menu-extras"],
      },
      { href: "/hours", label: "nav.hoursBusy", icon: "clock", needs: ["owner.hours.manage"] },
    ],
  },
  {
    group: "group.money",
    items: [
      { href: "/money", label: "nav.money", icon: "wallet", needs: ["owner.finance.view"] },
      { href: "/reports", label: "nav.reports", icon: "chart", needs: ["owner.report.view"] },
    ],
  },
  {
    group: "group.growth",
    items: [
      { href: "/reviews", label: "nav.reviews", icon: "message", needs: ["owner.report.view", "owner.menu.manage"] },
      { href: "/offers", label: "nav.offers", icon: "tag", needs: ["owner.menu.manage"] },
      { href: "/listing", label: "nav.listing", icon: "store", needs: ["owner.menu.manage"] },
    ],
  },
  {
    group: "group.teamSetup",
    items: [
      { href: "/staff", label: "nav.staff", icon: "users", needs: ["owner.staff.manage"] },
      // Profile, branches, papers, contract and going live (audit G-120, close-out A5). Owners only.
      { href: "/setup", label: "nav.setup", icon: "settings", needs: ["owner.staff.manage"], also: ["/compliance"] },
      // POS connection (docs/integrations/pos-api.md).
      { href: "/integrations", label: "nav.integrations", icon: "plug", needs: ["owner.staff.manage"] },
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
    items: section.items.filter(allowed).map((item) => ({ href: item.href, label: t(item.label), icon: item.icon, also: item.also })),
  })).filter((group) => group.items.length > 0);
  const branches = restaurants.flatMap((r) =>
    r.branches.map((b) => ({ ...b, restaurant: r.name })),
  );
  const restaurantNames = restaurants.map((r) => r.name).join(", ");
  const restaurantName = restaurants.find((r) => r.branches.some((b) => b.id === branch.id))?.name ?? restaurantNames;

  /*
   * The store status for the top bar: the branch's busy, pause and open state,
   * from the same answer the Hours page reads. Only for one branch, and only
   * shown when it could be read: the bar never claims a state it does not know.
   */
  const canSeeHours = permissions === null || permissions.includes("owner.hours.manage") || permissions.includes("owner.order.view");
  const canChangeHours = permissions === null || permissions.includes("owner.hours.manage");
  const hours =
    branch.isAll || branch.id === "" || !canSeeHours
      ? null
      : await api<Hours>(`/owner/branches/${branch.id}/hours`).catch(() => null);
  const locale = await getLocale();
  // Replies waiting, for the count beside Reviews (portal redesign).
  const canSeeReviews = permissions === null || permissions.includes("owner.report.view") || permissions.includes("owner.menu.manage");
  const reviewsWaiting = canSeeReviews
    ? await api<{ summary?: { unanswered?: number } }>(`/owner/branches/${branch.isAll || branch.id === "" ? "all" : branch.id}/reviews?filter=unanswered&per_page=1`)
        .then((r) => r.summary?.unanswered ?? 0)
        .catch(() => 0)
    : 0;

  return (
    <AppShell
      brandName={restaurantName || "TastyLife"}
      brandDetail={t("login.portal")}
      groups={groups}
      badges={{ "/reviews": reviewsWaiting }}
      searchBranch={branch.isAll || branch.id === "" ? "all" : branch.id}
      branchPicker={<BranchSelector branches={branches} selected={branch.id} rail />}
      person={{
        name: profile?.name || restaurantNames,
        detail: profile?.role || undefined,
        menu: (
          <div className="flex flex-col gap-1">
            <ThemeSwitcher />
            <LanguageSwitcher />
            <SignOutButton />
          </div>
        ),
      }}
      topLeft={
        <>
          <span className="min-w-0 max-w-40 truncate text-sm font-semibold text-ink md:hidden">{restaurantName}</span>
          <span className="md:hidden">
            <BranchSelector branches={branches} selected={branch.id} />
          </span>
          {hours && (
            <StoreStatus
              key={branch.id}
              branchId={branch.id}
              isOpen={hours.is_open}
              busy={
                hours.busy?.until
                  ? { extra_minutes: hours.busy.extra_minutes, until: hours.busy.until, started_at: hours.busy.started_at ?? null, seconds_left: hours.busy.seconds_left ?? 0 }
                  : null
              }
              pause={hours.pause ?? null}
              busyChoices={hours.busy_choices ?? [15, 30, 45]}
              pauseChoices={hours.pause_choices ?? [15, 30, 60]}
              timezone={hours.timezone || "Africa/Kinshasa"}
              locale={locale}
              canChange={canChangeHours}
            />
          )}
        </>
      }
      topRight={
        <>
          <SoundToggle />
          <OwnerNotifications />
          <span className="md:hidden">
            <UserMenu
              name={profile?.name || restaurantNames}
              detail={profile?.role || undefined}
              links={[{ href: "/account", label: t("nav.account"), icon: "user" }]}
            >
              <ThemeSwitcher />
              <LanguageSwitcher />
              <SignOutButton />
            </UserMenu>
          </span>
        </>
      }
      below={<LiveOrderAlerts />}
    >
      {children}
    </AppShell>
  );
}
