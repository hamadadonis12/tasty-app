import { ApiError, api } from "@/lib/api";
import { Card, Empty, ErrorPanel, ReadOnlyNotice } from "@/components/ui";
import { MenuItemRow } from "@/components/menu-item-row";
import { AddCategoryForm, AddItemForm, PhotoUpload } from "@/components/menu-editor";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Menu } from "@/lib/types";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * The menu, as this branch sells it.
 *
 * Prices, availability and stock are per branch: the same dish can be sold out
 * in Gombe and on the menu in Limete, which is why there is no "all branches"
 * version of this page.
 */
export default async function MenuPage() {
  const t = await getT();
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

  let menu: Menu;

  try {
    menu = await api<Menu>(`/owner/branches/${branch.id}/menu`);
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

      {canEdit && <AddCategoryForm branchId={branch.id} />}

      {menu.categories.length === 0 && <Empty title={t("menu.noCategories")} />}

      {menu.categories.map((category) => (
        <Card key={category.id} title={category.name}>
          <ul className="divide-y divide-black/10">
            {category.items.map((item) => (
              <li key={item.id} className="space-y-2 py-3">
                <MenuItemRow key={`${branch.id}-${item.id}`} branchId={branch.id} item={item} canEdit={canEdit} />
                {canEdit && <PhotoUpload branchId={branch.id} itemId={item.id} itemName={item.name} imageUrl={item.image_url} />}
              </li>
            ))}
          </ul>
          {canEdit && <AddItemForm branchId={branch.id} categoryId={category.id} />}
        </Card>
      ))}
    </>
  );
}
