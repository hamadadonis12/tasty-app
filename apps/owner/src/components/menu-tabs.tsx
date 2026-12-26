import Link from "next/link";

import { getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { myPermissions } from "@/lib/session";

const TABS: { href: string; label: MessageKey; needs: string[] }[] = [
  { href: "/menu", label: "menuTabs.dishes", needs: ["owner.menu.manage", "owner.inventory.manage"] },
  { href: "/menu-extras", label: "menuTabs.options", needs: ["owner.menu.manage"] },
  { href: "/menu-extras?show=combos", label: "menuTabs.combos", needs: ["owner.menu.manage"] },
  { href: "/menus", label: "menuTabs.menus", needs: ["owner.menu.manage"] },
  { href: "/menu-table", label: "menuTabs.table", needs: ["owner.menu.manage", "owner.inventory.manage"] },
];

/**
 * The menu's own pages as one row of tabs under the Menu title: the dishes,
 * which menu each branch sells, the spreadsheet view (with the CSV import
 * and export), and the extras. The rail keeps one Menu entry.
 */
export async function MenuTabs({ current }: { current: string }) {
  const t = await getT();
  const permissions = await myPermissions();
  const allowed = TABS.filter((tab) => permissions === null || tab.needs.some((p) => permissions.includes(p)));

  return (
    <nav aria-label={t("menuTabs.label")} className="-mx-3 overflow-x-auto px-3 sm:mx-0 sm:px-0">
      <div className="tl-tabs min-w-max">
        {allowed.map((tab) => (
          <Link key={tab.href} href={tab.href} aria-current={tab.href === current ? "page" : undefined}>
            {t(tab.label)}
          </Link>
        ))}
      </div>
    </nav>
  );
}
