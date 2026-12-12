import Link from "next/link";
import { redirect } from "next/navigation";

import { ApiError } from "@/lib/api";
import { ErrorPanel } from "@/components/ui";
import { BranchSelector } from "@/components/branch-selector";
import { LanguageSwitcher } from "@/components/language-switcher";
import { LiveOrderAlerts } from "@/components/live-order-alerts";
import { NavLink } from "@/components/nav-link";
import { SoundToggle } from "@/components/sound-toggle";
import { SignOutButton } from "@/components/sign-out-button";
import { myPermissions, ownedRestaurants, requireSession, selectedBranch } from "@/lib/session";
import { getT } from "@/lib/i18n/server";

/** Each page, and the permissions that make it useful (audit OP-06). */
const NAV = [
  { href: "/", label: "nav.dashboard", needs: [] },
  { href: "/orders", label: "nav.orders", needs: ["owner.order.view"] },
  { href: "/menu", label: "nav.menu", needs: ["owner.menu.manage", "owner.inventory.manage"] },
  // Restaurant portal, advanced pages: many dishes at once, offers, reviews.
  { href: "/menu-table", label: "nav.menuTable", needs: ["owner.menu.manage", "owner.inventory.manage"] },
  { href: "/offers", label: "nav.offers", needs: ["owner.menu.manage"] },
  { href: "/reviews", label: "nav.reviews", needs: ["owner.report.view", "owner.menu.manage"] },
  { href: "/hours", label: "nav.hours", needs: ["owner.hours.manage"] },
  { href: "/menu-extras", label: "nav.menuExtras", needs: ["owner.menu.manage"] },
  { href: "/listing", label: "nav.listing", needs: ["owner.menu.manage"] },
  { href: "/reports", label: "nav.reports", needs: ["owner.report.view"] },
  { href: "/money", label: "nav.money", needs: ["owner.finance.view"] },
  { href: "/staff", label: "nav.staff", needs: ["owner.staff.manage"] },
  // Profile, branches and going live (audit G-120). Owners only.
  { href: "/setup", label: "nav.setup", needs: ["owner.staff.manage"] },
  // Two-step sign-in (tracker G-69). Everyone.
  { href: "/account", label: "nav.account", needs: [] },
] as const;

/**
 * The portal shell: who is signed in, which branch they are working on, and
 * the five places they can go.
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
  const nav = NAV.filter(
    (item) => permissions === null || item.needs.length === 0 || item.needs.some((p) => permissions.includes(p)),
  );
  const branches = restaurants.flatMap((r) =>
    r.branches.map((b) => ({ ...b, restaurant: r.name })),
  );

  return (
    <div className="min-h-screen">
      <header className="sticky top-0 z-10 border-b border-black/10 bg-paper/95 backdrop-blur print:hidden">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-3 px-4 py-3">
          <Link href="/" className="text-lg font-semibold">
            TastyLife <span className="font-normal text-black/65">{t("login.portal")}</span>
          </Link>

          <span className="hidden text-sm text-black/65 sm:inline">
            {restaurants.map((r) => r.name).join(", ")}
          </span>

          <div className="ml-auto flex items-center gap-2">
            <LanguageSwitcher />
            <BranchSelector branches={branches} selected={branch.id} />
            <SoundToggle />
            <SignOutButton />
          </div>
        </div>

        <nav className="mx-auto max-w-6xl overflow-x-auto px-4 pb-2">
          <ul className="flex gap-1">
            {nav.map((item) => (
              <li key={item.href}>
                <NavLink href={item.href}>{t(item.label)}</NavLink>
              </li>
            ))}
          </ul>
        </nav>

        <LiveOrderAlerts />
      </header>

      <main className="mx-auto max-w-6xl space-y-4 px-4 py-5 print:max-w-none print:p-0">{children}</main>
    </div>
  );
}
