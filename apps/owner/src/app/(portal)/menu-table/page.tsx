import { MenuTabs } from "@/components/menu-tabs";
import { ApiError, api } from "@/lib/api";
import { Card, Empty, ErrorPanel, ReadOnlyNotice, PageHeader } from "@/components/ui";
import { MenuImport, MenuTable } from "@/components/menu-table";
import { rowsFrom, type SourceDish } from "@/lib/menu-table";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Menu } from "@/lib/types";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * The whole menu as one table (restaurant portal, "Menu table"), and as a
 * spreadsheet to download and import back. Per branch, like the menu page:
 * availability differs from one branch to the next.
 */
export default async function MenuTablePage() {
  const t = await getT();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <PageHeader title={t("menu.title")}>
          <MenuTabs current="/menu-table" />
        </PageHeader>
        <ReadOnlyNotice text={t("common.readOnlyNotice")} />
        <Empty title={t("common.chooseBranch")} detail={t("menu.allBranchesDetail")} />
      </>
    );
  }

  let menu: Menu;
  try {
    menu = await api<Menu>(`/owner/branches/${branch.id}/menu`);
  } catch (error) {
    return <ErrorPanel title={t("menu.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  const permissions = await myPermissions();
  const canEditMenu = permissions === null || permissions.includes("owner.menu.manage");
  const categories = menu.categories.map((c) => ({ id: c.id, name: c.name }));
  const rows = rowsFrom(menu.categories.map((c) => ({ id: c.id, items: c.items as unknown as SourceDish[] })));

  return (
    <>
      <PageHeader title={t("menu.title")} detail={`${branch.name}. ${canEditMenu ? t("menuTable.intro") : t("menuTable.introStaff")}`}>
        <MenuTabs current="/menu-table" />
      </PageHeader>

      {rows.length === 0 ? (
        <Empty title={t("menu.noCategories")} />
      ) : (
        <MenuTable branchId={branch.id} rows={rows} categories={categories} canEditMenu={canEditMenu} />
      )}

      {canEditMenu && (
        <Card title={t("menuTable.spreadsheet")}>
          <MenuImport branchId={branch.id} />
        </Card>
      )}
    </>
  );
}
