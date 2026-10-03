import { ApiError, api } from "@/lib/api";
import { Card, Empty, ErrorPanel, ReadOnlyNotice } from "@/components/ui";
import { MenuItemRow } from "@/components/menu-item-row";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Menu } from "@/lib/types";

export const dynamic = "force-dynamic";

/**
 * The menu, as this branch sells it.
 *
 * Prices, availability and stock are per branch: the same dish can be sold out
 * in Gombe and on the menu in Limete, which is why there is no "all branches"
 * version of this page.
 */
export default async function MenuPage() {
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <h1 className="text-xl font-semibold">Menu</h1>
        <ReadOnlyNotice />
        <Empty
          title="Choose a branch"
          detail="Prices, availability and stock belong to one branch at a time."
        />
      </>
    );
  }

  let menu: Menu;

  try {
    menu = await api<Menu>(`/owner/branches/${branch.id}/menu`);
  } catch (error) {
    return (
      <ErrorPanel
        title="Could not load the menu"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <h1 className="text-xl font-semibold">Menu · {branch.name}</h1>

      {menu.categories.length === 0 && <Empty title="No categories yet" />}

      {menu.categories.map((category) => (
        <Card key={category.id} title={category.name}>
          <ul className="divide-y divide-black/10">
            {category.items.map((item) => (
              <li key={item.id} className="py-3">
                <MenuItemRow branchId={branch.id} item={item} />
              </li>
            ))}
          </ul>
        </Card>
      ))}
    </>
  );
}
