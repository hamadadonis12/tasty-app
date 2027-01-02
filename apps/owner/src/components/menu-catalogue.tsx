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
import type { MessageKey } from "@/lib/i18n/translate";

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
  const [openId, setOpenIdRaw] = useState<string | null>(openDish ?? null);
  const [sheetPart, setSheetPart] = useState<"details" | "availability" | "options" | "photo">("details");
  // Every dish opens on its details.
  const setOpenId = (id: string | null) => {
    setSheetPart("details");
    setOpenIdRaw(id);
  };
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [overrides, setOverrides] = useState<Record<string, Availability>>({});
  const [rowError, setRowError] = useState<{ id: string; message: string | null } | null>(null);
  const [bulkPending, startBulk] = useTransition();
  const [bulkError, setBulkError] = useState<string | null>(null);
  const [categoryId, setCategoryId] = useState<string | null>(() => {
    // Opening a dish from another page shows its category.
    const holder = openDish ? categories.find((c) => c.items.some((i) => i.id === openDish)) : null;
    return holder?.id ?? categories[0]?.id ?? null;
  });
  const [query, setQuery] = useState("");
  const [addingCategory, setAddingCategory] = useState(false);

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

  const current = categories.find((c) => c.id === categoryId) ?? categories[0];
  const needle = query.trim().toLowerCase();
  // A search looks through every category; otherwise one category at a time.
  const shown: { category: MenuCategory; items: Dish[] }[] = needle
    ? categories
        .map((category) => ({
          category,
          items: (category.items as Dish[]).filter((d) => `${d.name} ${d.description ?? ""}`.toLowerCase().includes(needle)),
        }))
        .filter((group) => group.items.length > 0)
    : current
      ? [{ category: current, items: current.items as Dish[] }]
      : [];

  return (
    <div className="grid gap-5 lg:grid-cols-[13.75rem_minmax(0,1fr)] lg:gap-4">
      {/* Categories: a glass column on a laptop, a row to swipe on a phone. */}
      <nav
        aria-label={t("menu.categories")}
        className="tl-menu-rail min-w-0 lg:sticky lg:top-[calc(var(--tl-topbar-height)+1.5rem)] lg:min-h-[28rem] lg:self-start lg:p-3"
      >
        <ul className="-mx-3 flex gap-1 overflow-x-auto px-3 pb-1 lg:mx-0 lg:flex-col lg:overflow-visible lg:px-0 lg:pb-0">
          {categories.map((category) => {
            const active = !needle && current?.id === category.id;
            return (
              <li key={category.id} className="shrink-0">
                <button
                  type="button"
                  onClick={() => {
                    setCategoryId(category.id);
                    setQuery("");
                  }}
                  aria-current={active ? "true" : undefined}
                  className={`flex min-h-10 w-full items-center justify-between gap-3 whitespace-nowrap rounded-xl px-3 text-left text-sm ${
                    active ? "bg-muted font-extrabold text-ink" : "font-medium text-ink hover:bg-muted/60"
                  }`}
                >
                  <span className="truncate">{category.name}</span>
                  <span className="tabular-nums text-ink-muted">{category.items.length}</span>
                </button>
              </li>
            );
          })}
        </ul>
        {canEdit && (
          <div className="mt-3 hidden lg:block">
            {addingCategory ? (
              <AddCategoryForm branchId={branchId} menuId={menuId} stacked />
            ) : (
              <button
                type="button"
                onClick={() => setAddingCategory(true)}
                className="flex min-h-10 w-full items-center justify-center rounded-xl border border-dashed border-line-strong text-sm font-bold text-ink-muted hover:bg-muted/60 hover:text-ink"
              >
                {t("menu.addCategoryButton")}
              </button>
            )}
          </div>
        )}
      </nav>

      <div className="min-w-0 space-y-3">
        <div className="flex flex-wrap items-center gap-3">
          <h2 className="mr-auto text-lg font-extrabold text-ink">
            {needle ? t("menu.searchResults", { count: shown.reduce((n, g) => n + g.items.length, 0) }) : current?.name}
          </h2>
          {canEdit && !needle && current && current.items.length === 0 && (
            <RemoveCategoryButton branchId={branchId} categoryId={current.id} categoryName={current.name} />
          )}
          {canEdit && !needle && current && <AddItemForm branchId={branchId} categoryId={current.id} categoryName={current.name} primary />}
          <input
            type="search"
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            placeholder={t("menu.searchDishes")}
            aria-label={t("menu.searchDishes")}
            className="min-h-11 w-full rounded-control border border-line bg-surface px-4 text-sm sm:w-72"
          />
        </div>

        {selected.size > 0 && (
          <div
            role="region"
            aria-label={t("menu.bulkLabel")}
            className="sticky top-[calc(var(--tl-topbar-height)+0.5rem)] z-20 flex flex-wrap items-center gap-2 rounded-panel bg-[#141414] px-3 py-2 text-snow shadow-md"
          >
            <span className="mr-auto text-sm font-semibold">{t("menu.selectedCount", { count: selected.size })}</span>
            {(["available", "out_of_stock_until_open", "hidden"] as const).map((value) => (
              <button
                key={value}
                type="button"
                disabled={bulkPending}
                onClick={() => bulk(value)}
                className="min-h-10 rounded-control border border-snow/30 px-3 text-sm font-medium hover:bg-snow/10 disabled:opacity-50"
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

        {shown.length === 0 && (
          <p className="rounded-panel border border-dashed border-line-strong px-4 py-6 text-sm text-ink-muted">
            {needle ? t("menu.noSearchResults") : t("menu.categoryEmpty")}
          </p>
        )}

        {shown.map(({ category, items }) => (
          <section key={category.id} aria-label={category.name} className="space-y-2.5">
            {needle && <h3 className="pt-2 text-sm font-bold text-ink-muted">{category.name}</h3>}
            {items.length === 0 ? (
              <p className="rounded-panel border border-dashed border-line-strong px-4 py-6 text-sm text-ink-muted">{t("menu.categoryEmpty")}</p>
            ) : (
              <div className="overflow-hidden rounded-panel border bg-surface">
              {/* One ruled list with column names, like the quick edit table, not a pile of cards. */}
              <div aria-hidden="true" className="hidden items-center gap-4 border-b border-line px-4 py-2 text-xs font-semibold text-ink-muted sm:flex">
                <span className="w-5 shrink-0" />
                <span className="min-w-0 flex-1 pl-[4.5rem]">{t("menu.colDish")}</span>
                <span className="shrink-0">{t("menu.colPrice")}</span>
                <span className="w-[7.5rem] shrink-0 text-right">{t("menu.colStatus")}</span>
                <span className="w-11 shrink-0 text-right">{t("menu.colOnSale")}</span>
              </div>
              <ul className="divide-y divide-line">
                {items.map((dish) => {
                  const availability = availabilityOf(dish);
                  const on = availability === "available";
                  const price = dish.branch_price_centimes ?? dish.price_centimes;
                  const isSelected = openId === dish.id || selected.has(dish.id);
                  const noPhoto = !dish.image_url;
                  const meta = [
                    dish.description,
                    dish.modifier_groups.length > 0 ? t("menu.optionGroups", { count: dish.modifier_groups.length }) : null,
                    dish.branch_price_centimes != null ? t("menu.branchPriceShort", { branch: branchName }) : null,
                  ].filter(Boolean);
                  return (
                    <li
                      key={dish.id}
                      data-dish-row
                      data-selected={isSelected ? "true" : undefined}
                      className="group flex items-center gap-4 px-4 py-2.5 transition-colors hover:bg-muted/50 data-[selected=true]:bg-muted"
                    >
                      <label
                        className={`flex h-8 w-5 shrink-0 cursor-pointer items-center justify-center transition-opacity focus-within:opacity-100 group-hover:opacity-100 ${
                          selected.size > 0 ? "opacity-100" : "opacity-0"
                        }`}
                      >
                        <input
                          type="checkbox"
                          checked={selected.has(dish.id)}
                          onChange={(event) => select(dish.id, event.target.checked)}
                          aria-label={t("menu.selectDish", { item: dish.name })}
                          className="h-4 w-4"
                        />
                      </label>
                      <DishPhoto url={dish.image_url} name={dish.name} dimmed={!on} warn={noPhoto && canEdit} />
                      <button
                        type="button"
                        onClick={() => setOpenId(dish.id)}
                        aria-haspopup="dialog"
                        className="min-w-0 flex-1 rounded-control text-left"
                      >
                        <span className={`block truncate text-[0.9375rem] font-extrabold ${on ? "text-ink" : "text-ink-muted"}`}>{dish.name}</span>
                        {noPhoto && canEdit ? (
                          <span className="mt-0.5 block text-[0.8125rem] text-warning">{t("menu.noPhotoYet")}</span>
                        ) : (
                          meta.length > 0 && <span className="mt-0.5 line-clamp-1 block text-[0.8125rem] text-ink-muted">{meta.join(" · ")}</span>
                        )}
                      </button>
                      {noPhoto && canEdit && (
                        <button
                          type="button"
                          onClick={() => setOpenId(dish.id)}
                          className="hidden min-h-10 shrink-0 items-center rounded-control border border-line-strong bg-surface px-3 text-sm font-bold text-ink hover:bg-muted md:inline-flex"
                        >
                          {t("menu.addPhoto")}
                        </button>
                      )}
                      <span className="tl-num shrink-0 text-base font-extrabold text-ink">{money(price)}</span>
                      <span className="hidden w-[7.5rem] shrink-0 justify-end sm:inline-flex">
                        {dish.is_low_stock && on ? (
                          <Pill tone="warn">{t("menu.lowStockCount", { count: dish.stock_count ?? 0 })}</Pill>
                        ) : availability === "hidden" ? (
                          <Pill>{t("menu.hidden")}</Pill>
                        ) : on ? (
                          <Pill tone="good">{t("menu.available")}</Pill>
                        ) : (
                          <Pill tone="bad">{t("menu.soldOutToday")}</Pill>
                        )}
                      </span>
                      <Switch checked={on} onChange={(next) => toggle(dish, next)} label={t("menu.availableSwitch", { item: dish.name })} />
                      {rowError?.id === dish.id && <span className="basis-full text-[0.8125rem] text-danger">{rowError.message ?? t("menu.notSaved")}</span>}
                    </li>
                  );
                })}
              </ul>
              </div>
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
            {/* One part of the dish at a time, each with its own Save, instead
                of one long scroll with a Save under every block. */}
            <div role="tablist" aria-label={t("menu.editorParts")} className="tl-tabs mb-4 min-w-max">
              {(["details", "availability", "options", "photo"] as const)
                .filter((part) => (part === "options" ? canEdit || open.modifier_groups.length > 0 : part === "photo" ? canEdit : true))
                .map((part) => (
                  <button
                    key={part}
                    type="button"
                    role="tab"
                    aria-selected={part === sheetPart}
                    aria-current={part === sheetPart ? "page" : undefined}
                    onClick={() => setSheetPart(part)}
                  >
                    {t(`menu.section.${part}` as MessageKey)}
                  </button>
                ))}
            </div>
            {sheetPart === "details" && (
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
            )}
            {sheetPart === "availability" && (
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
            )}
            {sheetPart === "options" && (canEdit || open.modifier_groups.length > 0) && (
              <SheetSection title={t("menu.section.options")} detail={t("menu.section.optionsDetail")}>
                <OptionsEditor branchId={branchId} item={open} canEdit={canEdit} withRemove={false} />
              </SheetSection>
            )}
            {sheetPart === "photo" && canEdit && (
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

/** A dish's photo at 72 px, its first letter when it has none, or "!" when the owner should add one. */
function DishPhoto({ url, name, dimmed, warn = false }: { url: string | null; name: string; dimmed: boolean; warn?: boolean }) {
  const box = "h-14 w-14 shrink-0 rounded-xl";
  if (url) {
    return (
      // eslint-disable-next-line @next/next/no-img-element -- served from the storage disk, any host
      <img src={url} alt="" loading="lazy" className={`${box} object-cover ${dimmed ? "opacity-50 grayscale" : ""}`} />
    );
  }
  if (warn) {
    return (
      <span aria-hidden="true" className={`${box} flex items-center justify-center bg-warning-soft text-xl font-extrabold text-warning`}>
        !
      </span>
    );
  }
  return (
    <span
      aria-hidden="true"
      className={`${box} flex items-center justify-center bg-[radial-gradient(circle_at_35%_30%,#fff6ea,#f3dcc0)] font-display text-2xl font-semibold text-[#c98e58] dark:bg-[radial-gradient(circle_at_35%_30%,#2a2420,#1d2024)] ${dimmed ? "opacity-60 grayscale" : ""}`}
    >
      {name.trim().charAt(0).toUpperCase()}
    </span>
  );
}
