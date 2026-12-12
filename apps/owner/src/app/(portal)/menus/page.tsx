import { ApiError, api } from "@/lib/api";
import { Empty, ErrorPanel, ReadOnlyNotice } from "@/components/ui";
import { MenusManager } from "@/components/menus-manager";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import type { MenusPayload } from "@/lib/ops-types";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * A restaurant's menus and which branch sells which (restaurant ops, item
 * 4), seen from the branch chosen in the header's branch switcher. A menu
 * sold by several branches is shared: one edit changes it for all of them.
 */
export default async function MenusPage() {
  const t = await getT();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <h1 className="text-xl font-semibold">{t("menus.title")}</h1>
        <ReadOnlyNotice text={t("common.readOnlyNotice")} />
        <Empty title={t("common.chooseBranch")} detail={t("menus.allBranchesDetail")} />
      </>
    );
  }

  let data: MenusPayload;

  try {
    data = await api<MenusPayload>(`/owner/branches/${branch.id}/menus`);
  } catch (error) {
    return (
      <ErrorPanel
        title={t("menus.loadFailed")}
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
      />
    );
  }

  const permissions = await myPermissions();
  const canEdit = permissions === null || permissions.includes("owner.menu.manage");

  return (
    <>
      <h1 className="text-xl font-semibold">{t("menus.titleFor", { branch: branch.name })}</h1>
      <p className="text-sm text-black/65">{t("menus.intro")}</p>
      <MenusManager key={branch.id} branchId={branch.id} data={data} canEdit={canEdit} />
    </>
  );
}
