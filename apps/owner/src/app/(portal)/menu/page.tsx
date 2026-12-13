import { ApiError, api } from "@/lib/api";
import { Card, Empty, ErrorPanel, ReadOnlyNotice } from "@/components/ui";
import { MenuItemRow } from "@/components/menu-item-row";
import { AddCategoryForm, AddItemForm, PhotoUpload, RemoveCategoryButton } from "@/components/menu-editor";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Menu } from "@/lib/types";
import type { MenusPayload } from "@/lib/ops-types";
import { BranchPriceField } from "@/components/branch-price";
import Link from "next/link";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * The menu, as this branch sells it.
 *
 * Prices, availability and stock are per branch: the same dish can be sold out
 * in Gombe and on the menu in Limete, which is why there is no "all branches"
 * version of this page.
 */
/** What the menu answer adds for menus per branch (restaurant ops, item 4). */
type MenuWithChoice = Menu & {
  menu?: { id: string; name: string; sold_here: boolean; branch_ids: string[] };
};

type ItemPrices = { branch_price_centimes?: number | null };

export default async function MenuPage({ searchParams }: { searchParams: Promise<{ menu?: string }> }) {
  const t = await getT();
  const { menu: chosen } = await searchParams;
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <h1 className="text-xl font-semibold">{t("menu.title")}</h1>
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

  return (
    <>
      <h1 className="text-xl font-semibold">{t("menu.titleFor", { branch: branch.name })}</h1>

      {/* One menu at a time; the Menus page says which branches sell which. */}
      {menus && menus.menus.length > 0 && (
        <nav aria-label={t("menus.switcher")} className="flex flex-wrap items-center gap-2 text-sm">
          {menus.menus.map((m) => (
            <Link
              key={m.id}
              href={`/menu?menu=${m.id}`}
              aria-current={menu.menu?.id === m.id ? "page" : undefined}
              className={`min-h-11 rounded-xl px-3 py-2.5 ${
                menu.menu?.id === m.id ? "bg-ink text-white" : "border border-black/15 bg-white"
              }`}
            >
              {m.name}
              {!m.sold_here && <span className="ml-1 text-xs opacity-70">({t("menus.notSoldHere")})</span>}
            </Link>
          ))}
          <Link href="/menus" className="min-h-11 py-2.5 font-medium underline">
            {t("menus.manage")}
          </Link>
        </nav>
      )}

      {menu.menu && menu.menu.branch_ids.length > 1 && (
        <p className="text-sm text-black/65">{t("menus.sharedNotice", { count: menu.menu.branch_ids.length })}</p>
      )}

      {canEdit && <AddCategoryForm branchId={branch.id} menuId={menu.menu?.id} />}

      {menu.categories.length === 0 && <Empty title={t("menu.noCategories")} />}

      {menu.categories.map((category) => (
        <Card key={category.id} title={category.name}>
          <ul className="divide-y divide-black/10">
            {category.items.map((item) => (
              <li key={item.id} className="space-y-2 py-3">
                <MenuItemRow key={`${branch.id}-${item.id}`} branchId={branch.id} item={item} canEdit={canEdit} />
                {canEdit && (
                  <BranchPriceField
                    key={`price-${branch.id}-${item.id}`}
                    branchId={branch.id}
                    branchName={branch.name}
                    itemId={item.id}
                    itemName={item.name}
                    menuPrice={item.price_centimes}
                    branchPrice={(item as ItemPrices).branch_price_centimes ?? null}
                  />
                )}
                {canEdit && <PhotoUpload branchId={branch.id} itemId={item.id} itemName={item.name} imageUrl={item.image_url} />}
              </li>
            ))}
          </ul>
          {category.items.length === 0 && <p className="py-2 text-sm text-black/65">{t("menu.categoryEmpty")}</p>}
          <div className="flex flex-wrap items-center gap-3">
            {canEdit && <AddItemForm branchId={branch.id} categoryId={category.id} />}
            {canEdit && category.items.length === 0 && (
              <RemoveCategoryButton branchId={branch.id} categoryId={category.id} categoryName={category.name} />
            )}
          </div>
        </Card>
      ))}
    </>
  );
}
