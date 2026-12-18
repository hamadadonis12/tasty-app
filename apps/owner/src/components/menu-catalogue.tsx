"use client";

import { useState, useTransition } from "react";

import { setAvailability } from "@/lib/actions";
import { money } from "@/lib/format";
import type { MenuCategory, MenuItem } from "@/lib/types";
import { useT } from "@/components/i18n-provider";
import { AddCategoryForm, AddItemForm, PhotoUpload, RemoveCategoryButton } from "@/components/menu-editor";
import { DishAvailability, MenuItemRow } from "@/components/menu-item-row";
import { OptionsEditor, RemoveDish } from "@/components/options-editor";
import { BranchPriceField } from "@/components/branch-price";
import { SheetSection, SideSheet } from "@/components/side-sheet";
import { Switch } from "@/components/switch";
import { ErrorPanel, Pill } from "@/components/ui";

type Dish = MenuItem & { branch_price_centimes?: number | null };
type Availability = MenuItem["availability"];

/**
 * The menu as a catalogue (portal design 2026): categories down the left,
 * dishes as rows - photo, name, a line of description, price, and a switch
 * for whether it can be ordered right now. Clicking a dish opens its side
 * sheet with everything else: details, availability and this branch's
 * price, options, photo. Ticking rows brings up a bar to change many at once.
 *
 * Every edit goes through the same actions as before; nothing here decides
 * what a branch may sell.
 */
export function MenuCatalogue({
  branchId,
  branchName,
  categories,
  canEdit,
  menuId,
  openDish,
}: {
  branchId: string;
  branchName: string;
  categories: MenuCategory[];
  canEdit: boolean;
  menuId?: string;
  /** A dish to open at once (from the Extras page's Edit). */
  openDish?: string;
}) {
  const t = useT();
  const [openId, setOpenId] = useState<string | null>(openDish ?? null);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [overrides, setOverrides] = useState<Record<string, Availability>>({});
  const [rowError, setRowError] = useState<{ id: string; message: string | null } | null>(null);
  const [bulkPending, startBulk] = useTransition();
  const [bulkError, setBulkError] = useState<string | null>(null);

  const dishes = categories.flatMap((c) => c.items as Dish[]);
  const open = dishes.find((d) => d.id === openId) ?? null;
  const openCategory = open ? categories.find((c) => c.items.some((i) => i.id === open.id)) : null;
  const availabilityOf = (dish: Dish): Availability => overrides[dish.id] ?? dish.availability;

  function toggle(dish: Dish, on: boolean) {
    const next: Availability = on ? "available" : "out_of_stock_until_open";
    const before = availabilityOf(dish);
    setRowError(null);
    setOverrides((o) => ({ ...o, [dish.id]: next }));
    void setAvailability(branchId, dish.id, next).then((result) => {
      if (!result.ok) {
        setOverrides((o) => ({ ...o, [dish.id]: before }));
        setRowError({ id: dish.id, message: result.message });
      }
    });
  }

  function bulk(next: Availability) {
    const ids = [...selected];
    setBulkError(null);
    startBulk(async () => {
      const failed: string[] = [];
      for (const id of ids) {
        const result = await setAvailability(branchId, id, next);
        if (result.ok) setOverrides((o) => ({ ...o, [id]: next }));
        else failed.push(dishes.find((d) => d.id === id)?.name ?? id);
      }
      if (failed.length > 0) setBulkError(t("menu.bulkFailed", { dishes: failed.join(", ") }));
      else setSelected(new Set());
    });
  }

  const select = (id: string, on: boolean) =>
    setSelected((s) => {
      const next = new Set(s);
      if (on) next.add(id);
      else next.delete(id);
      return next;
    });

  return (
    <div className="grid gap-5 lg:grid-cols-[13.5rem_minmax(0,1fr)] lg:gap-8">
      {/* Categories: a column on a laptop, a row to swipe on a phone. */}
      <nav aria-label={t("menu.categories")} className="min-w-0 lg:sticky lg:top-[calc(var(--tl-topbar-height)+1.5rem)] lg:self-start">
        <ul className="-mx-3 flex gap-1 overflow-x-auto px-3 pb-1 lg:mx-0 lg:flex-col lg:overflow-visible lg:px-0">
          {categories.map((category) => (
            <li key={category.id} className="shrink-0">
              <a
                href={`#category-${category.id}`}
                className="flex min-h-10 items-center justify-between gap-3 whitespace-nowrap rounded-control border border-line bg-surface px-3 text-sm font-medium text-ink hover:border-line-strong lg:border-transparent lg:bg-transparent lg:hover:bg-surface"
              >
                <span className="truncate">{category.name}</span>
                <span className="tabular-nums text-ink-subtle">{category.items.length}</span>
              </a>
            </li>
          ))}
        </ul>
        {canEdit && (
          <div className="mt-3 hidden border-t border-line pt-3 lg:block">
            <AddCategoryForm branchId={branchId} menuId={menuId} stacked />
          </div>
        )}
      </nav>

      <div className="min-w-0 space-y-7">
        {selected.size > 0 && (
          <div
            role="region"
            aria-label={t("menu.bulkLabel")}
            className="sticky top-[calc(var(--tl-topbar-height)+0.5rem)] z-20 flex flex-wrap items-center gap-2 rounded-panel border border-ink bg-ink px-3 py-2 text-surface shadow-md"
          >
            <span className="mr-auto text-sm font-semibold">{t("menu.selectedCount", { count: selected.size })}</span>
            {(["available", "out_of_stock_until_open", "hidden"] as const).map((value) => (
              <button
                key={value}
                type="button"
                disabled={bulkPending}
                onClick={() => bulk(value)}
                className="min-h-10 rounded-control border border-surface/30 px-3 text-sm font-medium hover:bg-surface/10 disabled:opacity-50"
              >
                {t(`menu.bulk.${value}`)}
              </button>
            ))}
            <button type="button" onClick={() => setSelected(new Set())} className="min-h-10 rounded-control px-3 text-sm font-medium underline-offset-2 hover:underline">
              {t("menu.clearSelection")}
            </button>
          </div>
        )}
        {bulkError && <ErrorPanel title={t("menu.bulkFailedTitle")} detail={bulkError} />}

        {categories.map((category) => (
          <section key={category.id} id={`category-${category.id}`} aria-labelledby={`category-${category.id}-title`} className="scroll-mt-28">
            <header className="mb-2 flex flex-wrap items-center gap-x-3 gap-y-1">
              <h2 id={`category-${category.id}-title`} className="text-[1.0625rem] font-semibold text-ink">
                {category.name}
              </h2>
              <span className="text-sm text-ink-subtle">{t("menu.dishCount", { count: category.items.length })}</span>
              <span className="ml-auto flex items-center gap-1">
                {canEdit && category.items.length === 0 && (
                  <RemoveCategoryButton branchId={branchId} categoryId={category.id} categoryName={category.name} />
                )}
                {canEdit && <AddItemForm branchId={branchId} categoryId={category.id} categoryName={category.name} />}
              </span>
            </header>

            {category.items.length === 0 ? (
              <p className="rounded-panel border border-dashed border-line-strong px-4 py-5 text-sm text-ink-muted">{t("menu.categoryEmpty")}</p>
            ) : (
              <ul className="grid grid-cols-[repeat(auto-fill,minmax(15rem,1fr))] gap-4">
                {(category.items as Dish[]).map((dish) => {
                  const availability = availabilityOf(dish);
                  const on = availability === "available";
                  const price = dish.branch_price_centimes ?? dish.price_centimes;
                  const isSelected = openId === dish.id || selected.has(dish.id);
                  return (
                    <li
                      key={dish.id}
                      data-dish-row
                      data-selected={isSelected ? "true" : undefined}
                      className="group relative flex flex-col overflow-hidden rounded-[1.125rem] border border-line bg-surface transition-shadow hover:shadow-[0_8px_24px_rgba(31,26,20,0.08)] data-[selected=true]:border-ink"
                    >
                      <div className="relative">
                        <DishPhoto url={dish.image_url} name={dish.name} dimmed={!on} />
                        <label className="absolute left-3 top-3 inline-flex h-8 w-8 cursor-pointer items-center justify-center rounded-full bg-surface/90 shadow-sm">
                          <input
                            type="checkbox"
                            checked={selected.has(dish.id)}
                            onChange={(event) => select(dish.id, event.target.checked)}
                            aria-label={t("menu.selectDish", { item: dish.name })}
                          />
                        </label>
                        <span className="absolute right-3 top-3 flex flex-wrap justify-end gap-1.5 empty:hidden">
                          {availability === "hidden" && <Pill>{t("menu.hidden")}</Pill>}
                          {availability === "out_of_stock_until_open" && <Pill tone="bad">{t("menu.soldOut")}</Pill>}
                          {dish.is_low_stock && <Pill tone="warn">{t("menu.lowStockCount", { count: dish.stock_count ?? 0 })}</Pill>}
                        </span>
                      </div>
                      <div className="flex flex-1 flex-col gap-3 px-4 pb-4 pt-3.5">
                        <button
                          type="button"
                          onClick={() => setOpenId(dish.id)}
                          aria-haspopup="dialog"
                          className="min-w-0 flex-1 rounded-control text-left"
                        >
                          <span className={`block truncate text-[0.9375rem] font-semibold ${on ? "text-ink" : "text-ink-muted"}`}>{dish.name}</span>
                          {dish.description && <span className="mt-0.5 line-clamp-2 block text-[0.8125rem] leading-snug text-ink-muted">{dish.description}</span>}
                          {dish.modifier_groups.length > 0 && (
                            <span className="mt-1 block text-[0.8125rem] text-ink-subtle">{t("menu.optionGroups", { count: dish.modifier_groups.length })}</span>
                          )}
                        </button>
                        <div className="flex items-center gap-3">
                          <span className="min-w-0 flex-1">
                            <span className="tl-num block text-base font-bold text-ink">{money(price)}</span>
                            {dish.branch_price_centimes != null && (
                              <span className="block truncate text-[0.75rem] text-ink-subtle">{t("menu.branchPriceShort", { branch: branchName })}</span>
                            )}
                          </span>
                          <Switch checked={on} onChange={(next) => toggle(dish, next)} label={t("menu.availableSwitch", { item: dish.name })} />
                        </div>
                        {rowError?.id === dish.id && <span className="text-[0.8125rem] text-danger">{rowError.message ?? t("menu.notSaved")}</span>}
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </section>
        ))}

        {canEdit && (
          <div className="lg:hidden">
            <AddCategoryForm branchId={branchId} menuId={menuId} inputId="new-category-bottom" />
          </div>
        )}
      </div>

      <SideSheet
        open={open !== null}
        title={open?.name ?? ""}
        detail={open ? [openCategory?.name, money(open.branch_price_centimes ?? open.price_centimes)].filter(Boolean).join(", ") : undefined}
        onClose={() => setOpenId(null)}
        footer={open && canEdit ? <RemoveDish key={open.id} branchId={branchId} item={open} /> : undefined}
      >
        {open && (
          <div key={open.id}>
            <SheetSection title={t("menu.section.details")}>
              {canEdit ? (
                <MenuItemRow branchId={branchId} item={open} canEdit />
              ) : (
                <div className="space-y-1 text-sm">
                  <p className="font-medium">{open.name}</p>
                  {open.description && <p className="text-ink-muted">{open.description}</p>}
                  <p className="tl-num">{money(open.price_centimes)}</p>
                </div>
              )}
            </SheetSection>
            <SheetSection title={t("menu.section.availability")} detail={t("menu.section.availabilityDetail", { branch: branchName })}>
              <div className="space-y-5">
                <DishAvailability branchId={branchId} item={open} />
                {canEdit && (
                  <BranchPriceField
                    branchId={branchId}
                    branchName={branchName}
                    itemId={open.id}
                    itemName={open.name}
                    menuPrice={open.price_centimes}
                    branchPrice={open.branch_price_centimes ?? null}
                  />
                )}
              </div>
            </SheetSection>
            {(canEdit || open.modifier_groups.length > 0) && (
              <SheetSection title={t("menu.section.options")} detail={t("menu.section.optionsDetail")}>
                <OptionsEditor branchId={branchId} item={open} canEdit={canEdit} withRemove={false} />
              </SheetSection>
            )}
            {canEdit && (
              <SheetSection title={t("menu.section.photo")} detail={t("menu.section.photoDetail")}>
                <PhotoUpload branchId={branchId} itemId={open.id} itemName={open.name} imageUrl={open.image_url} />
              </SheetSection>
            )}
          </div>
        )}
      </SideSheet>
    </div>
  );
}

/** A dish's photo at 56 px, or its first letter on the counter colour when it has none. */
function DishPhoto({ url, name, dimmed }: { url: string | null; name: string; dimmed: boolean }) {
  if (url) {
    return (
      // eslint-disable-next-line @next/next/no-img-element -- served from the storage disk, any host
      <img src={url} alt="" loading="lazy" className={`aspect-[4/3] w-full object-cover ${dimmed ? "opacity-50 grayscale" : ""}`} />
    );
  }
  return (
    <span
      aria-hidden="true"
      className={`flex aspect-[4/3] w-full items-center justify-center bg-[radial-gradient(circle_at_35%_30%,#fff6ea,#f3dcc0)] font-display text-4xl font-semibold text-[#c98e58] dark:bg-[radial-gradient(circle_at_35%_30%,#2a2420,#1d2024)] ${dimmed ? "opacity-60 grayscale" : ""}`}
    >
      {name.trim().charAt(0).toUpperCase()}
    </span>
  );
}
