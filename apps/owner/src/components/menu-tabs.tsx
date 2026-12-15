import Link from "next/link";

import { getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { myPermissions } from "@/lib/session";

const TABS: { href: string; label: MessageKey; needs: string[] }[] = [
  { href: "/menu", label: "menuTabs.dishes", needs: ["owner.menu.manage", "owner.inventory.manage"] },
  { href: "/menus", label: "nav.menus", needs: ["owner.menu.manage"] },
  { href: "/menu-table", label: "menuTabs.table", needs: ["owner.menu.manage", "owner.inventory.manage"] },
  { href: "/menu-extras", label: "nav.menuExtras", needs: ["owner.menu.manage"] },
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
      <ul className="flex min-w-max gap-1 border-b border-line">
        {allowed.map((tab) => (
          <li key={tab.href}>
            <Link
              href={tab.href}
              aria-current={tab.href === current ? "page" : undefined}
              className={`-mb-px inline-flex min-h-10 items-center border-b-2 px-3 text-sm font-medium ${
                tab.href === current ? "border-brand text-ink" : "border-transparent text-ink-muted hover:text-ink"
              }`}
            >
              {t(tab.label)}
            </Link>
          </li>
        ))}
      </ul>
    </nav>
  );
}
