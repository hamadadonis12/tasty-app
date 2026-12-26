import Link from "next/link";

import { ApiError, api } from "@/lib/api";
import { BUTTON, Empty, ErrorPanel, PageHeader, ReadOnlyNotice } from "@/components/ui";
import { MenuCatalogue } from "@/components/menu-catalogue";
import { MenuTabs } from "@/components/menu-tabs";
import { AddCategoryForm } from "@/components/menu-editor";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Menu } from "@/lib/types";
import type { MenusPayload } from "@/lib/ops-types";
import { getLocale, getT } from "@/lib/i18n/server";

const LIST_TAGS = { en: "en", fr: "fr", ln: "fr", sw: "sw", lua: "fr" } as const;

/** "Gombe and Limete", "Gombe, Limete et Ngaliema". */
function listJoin(items: string[], locale: keyof typeof LIST_TAGS): string {
  return new Intl.ListFormat(LIST_TAGS[locale], { type: "conjunction" }).format(items);
}

export const dynamic = "force-dynamic";

/** What the menu answer adds for menus per branch (restaurant ops, item 4). */
type MenuWithChoice = Menu & {
  menu?: { id: string; name: string; sold_here: boolean; branch_ids: string[] };
};

/**
 * The menu, as this branch sells it: a catalogue of dishes, each opening a
 * side sheet (portal design 2026).
 *
 * Prices, availability and stock are per branch: the same dish can be sold out
 * in Gombe and on the menu in Limete, which is why there is no "all branches"
 * version of this page.
 */
export default async function MenuPage({ searchParams }: { searchParams: Promise<{ menu?: string; dish?: string }> }) {
  const t = await getT();
  const { menu: chosen, dish: openDish } = await searchParams;
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <PageHeader title={t("menu.title")} />
        <ReadOnlyNotice text={t("common.readOnlyNotice")} />
        <Empty title={t("common.chooseBranch")} detail={t("menu.allBranchesDetail")} />
      </>
    );
  }

  let menu: MenuWithChoice;
  let menus: MenusPayload | null = null;

  try {
    const query = chosen && /^[0-9a-f-]{36}$/i.test(chosen) ? `?menu=${chosen}` : "";
    [menu, menus] = await Promise.all([
      api<MenuWithChoice>(`/owner/branches/${branch.id}/menu${query}`),
      api<MenusPayload>(`/owner/branches/${branch.id}/menus`).catch(() => null),
    ]);
  } catch (error) {
    return (
      <ErrorPanel
        title={t("menu.loadFailed")}
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
      />
    );
  }

  // Adding dishes is the owner's (menu.manage); staff only mark stock.
  const permissions = await myPermissions();
  const canEdit = permissions === null || permissions.includes("owner.menu.manage");
  const dishCount = menu.categories.reduce((sum, c) => sum + c.items.length, 0);
  // The branches that sell this menu, by name: "sold at Gombe and Limete".
  const allBranches = restaurants.flatMap((r) => r.branches);
  const soldAt = (menu.menu?.branch_ids ?? []).map((id) => allBranches.find((b) => b.id === id)?.name).filter((n): n is string => Boolean(n));
  const locale = await getLocale();

  return (
    <>
      <PageHeader
        title={t("menu.title")}
        detail={[
          menu.menu?.name,
          t("menu.soldAt", { branches: soldAt.length > 0 ? listJoin(soldAt, locale) : branch.name }),
          t("menu.dishCount", { count: dishCount }),
        ]
          .filter(Boolean)
          .join(" · ")}
        actions={
          canEdit && (
            <Link href="/menu-table" className={BUTTON.secondary}>
              {t("menu.importCsv")}
            </Link>
          )
        }
      >
        <MenuTabs current="/menu" />
      </PageHeader>

      {/* One menu at a time; the Menus tab says which branches sell which. */}
      {menus && menus.menus.length > 1 && (
        <nav aria-label={t("menus.switcher")} className="flex flex-wrap items-center gap-2 text-sm">
          {menus.menus.map((m) => (
            <Link
              key={m.id}
              href={`/menu?menu=${m.id}`}
              aria-current={menu.menu?.id === m.id ? "page" : undefined}
              className={`inline-flex min-h-10 items-center rounded-control border px-3 font-medium ${
                menu.menu?.id === m.id ? "border-ink bg-ink text-surface" : "border-line-strong bg-surface text-ink hover:bg-muted"
              }`}
            >
              {m.name}
              {!m.sold_here && <span className="ml-1.5 font-normal opacity-75">({t("menus.notSoldHere")})</span>}
            </Link>
          ))}
        </nav>
      )}

      {menu.categories.length === 0 ? (
        <Empty
          title={t("menu.noCategories")}
          detail={canEdit ? t("menu.noCategoriesDetail") : undefined}
          action={canEdit ? <AddCategoryForm branchId={branch.id} menuId={menu.menu?.id} /> : undefined}
        />
      ) : (
        <MenuCatalogue
          openDish={openDish && /^[0-9a-f-]{36}$/.test(openDish) ? openDish : undefined}
          key={branch.id}
          branchId={branch.id}
          branchName={branch.name}
          categories={menu.categories}
          canEdit={canEdit}
          menuId={menu.menu?.id}
        />
      )}
    </>
  );
}
