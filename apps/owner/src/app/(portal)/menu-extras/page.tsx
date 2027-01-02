import { MenuTabs } from "@/components/menu-tabs";
import { ActionForm } from "@/components/action-form";
import { Empty, ErrorPanel, Pill, ReadOnlyNotice, PageHeader } from "@/components/ui";
import { ApiError, api, money } from "@/lib/api";
import { addPhoto, removePhoto, saveMarks, saveServingTimes, setComboActive } from "@/lib/catalogue-actions";
import { ComboNew } from "@/components/combo-form";
import { ALLERGENS, DIETARY, type Combo, type MenuCategory, type ServingTime } from "@/lib/catalogue-types";
import { getT } from "@/lib/i18n/server";
import type { ModifierGroup } from "@/lib/types";
import type { MessageKey, Translator } from "@/lib/i18n/translate";
import { ownedRestaurants, selectedBranch } from "@/lib/session";
import { TimeField } from "@/components/date-time-fields";

export const dynamic = "force-dynamic";

const WEEKDAYS = [0, 1, 2, 3, 4, 5, 6] as const;

/**
 * What a menu carries beyond names and prices (audit G-125): when a dish or
 * a category is served, allergens and dietary marks, extra photos, and
 * combos sold at one bundle price. These apply to every branch of the
 * restaurant, like the menu text.
 */
export default async function MenuExtrasPage(props: { searchParams?: Promise<{ show?: string }> } = {}) {
  const combosOnly = (await props.searchParams)?.show === "combos";
  const tab = combosOnly ? "/menu-extras?show=combos" : "/menu-extras";
  const t = await getT();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll || branch.id === "") {
    return (
      <>
        <PageHeader title={t("menu.title")}>
          <MenuTabs current={tab} />
        </PageHeader>
        <ReadOnlyNotice text={t("common.readOnlyNotice")} />
        <Empty title={t("common.chooseBranch")} />
      </>
    );
  }

  let categories: MenuCategory[];
  let combos: Combo[];
  let currency = "CDF";

  try {
    const [menu, list] = await Promise.all([
      api<{ branch: { currency?: string }; categories: MenuCategory[] }>(`/owner/branches/${branch.id}/menu`),
      api<Combo[]>(`/owner/branches/${branch.id}/menu/combos`),
    ]);
    categories = menu.categories;
    combos = list;
    currency = menu.branch.currency ?? "CDF";
  } catch (error) {
    return <ErrorPanel title={t("menu.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  const dishes = categories.flatMap((c) => c.items);

  // Every option group on the menu, the same group on several dishes counted once.
  type Group = { name: string; choices: string; rule: string; required: boolean; dishes: { id: string; name: string }[] };
  const groups = new Map<string, Group>();
  for (const dish of dishes) {
    for (const group of (dish as { modifier_groups?: ModifierGroup[] }).modifier_groups ?? []) {
      const choices = group.modifiers
        .map((m) => (m.price_delta_centimes > 0 ? `${m.name} +${money(m.price_delta_centimes, currency)}` : m.name))
        .join(" · ");
      const key = `${group.name.toLowerCase()}|${choices}`;
      const rule =
        group.min_select === group.max_select
          ? t("extras.pickExactly", { count: group.max_select })
          : group.min_select > 0
            ? t("extras.pickBetween", { min: group.min_select, max: group.max_select })
            : t("extras.pickUpTo", { count: group.max_select });
      const entry: Group = groups.get(key) ?? { name: group.name, choices, rule: group.required ? `${rule} · ${t("extras.required")}` : rule, required: group.required, dishes: [] };
      entry.dishes.push({ id: String(dish.id), name: String(dish.name) });
      groups.set(key, entry);
    }
  }

  return (
    <>
      <PageHeader title={t("menu.title")} detail={combosOnly ? t("extras.combosIntro") : t("extras.intro")}>
        <MenuTabs current={tab} />
      </PageHeader>

      {!combosOnly && (
        <>
      <section aria-labelledby="option-groups" className="space-y-3">
        <div>
          <h2 id="option-groups" className="text-lg font-extrabold text-ink">
            {t("extras.optionsTitle")}
          </h2>
          <p className="mt-0.5 text-sm text-ink-muted">{t("extras.optionsDetail")}</p>
        </div>
        {groups.size === 0 ? (
          <p className="rounded-panel border border-dashed border-line-strong px-4 py-6 text-sm text-ink-muted">{t("extras.noOptions")}</p>
        ) : (
          <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            {[...groups.values()].map((g) => (
              <li key={`${g.name}-${g.choices}`} className="rounded-panel border bg-surface p-4">
                <div className="flex items-start justify-between gap-3">
                  <h3 className="text-[0.9375rem] font-extrabold text-ink">{g.name}</h3>
                  <span className={`shrink-0 text-xs font-bold ${g.required ? "text-danger" : "text-ink-muted"}`}>{g.rule}</span>
                </div>
                <p className="mt-1.5 text-sm text-ink">{g.choices}</p>
                <div className="mt-3 flex items-center justify-between gap-3">
                  <span className="text-xs text-ink-muted" title={g.dishes.map((d) => d.name).join(", ")}>
                    {t("extras.onDishes", { count: g.dishes.length })}
                  </span>
                  <a href={`/menu?dish=${g.dishes[0]?.id ?? ""}`} className="inline-flex min-h-9 items-center rounded-control border border-line-strong bg-surface px-3 text-sm font-bold hover:bg-muted">
                    {t("extras.edit")}
                  </a>
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>

        </>
      )}

      {combosOnly && (
      <div className="grid items-start gap-4">
        <section aria-labelledby="combos-title" className="space-y-2.5">
          <div className="flex items-center justify-between gap-3">
            <h2 id="combos-title" className="text-lg font-extrabold text-ink">{t("extras.combos")}</h2>
            <ComboNew branchId={branch.id} currency={currency} dishes={dishes.map((d) => ({ id: d.id, name: d.name, price_centimes: d.price_centimes }))} />
          </div>
          {combos.length === 0 && <Empty title={t("extras.noCombos")} />}
          <ul className="space-y-2.5">
            {combos.map((combo) => (
              <li key={combo.id} className="flex flex-wrap items-center gap-4 rounded-panel border bg-surface p-3 pr-4">
                <span aria-hidden="true" className="flex h-14 w-14 shrink-0 items-center justify-center rounded-xl bg-brand-soft text-lg font-extrabold text-brand-text">
                  {combo.name.trim().charAt(0).toUpperCase()}
                </span>
                <div className="min-w-0 flex-1">
                  <p className="flex flex-wrap items-center gap-2 font-extrabold text-ink">
                    {combo.name}
                    {!combo.active && <Pill tone="warn">{t("extras.hidden")}</Pill>}
                  </p>
                  <p className="text-sm text-ink-muted">{combo.items.map((i) => (i.quantity > 1 ? `${i.quantity} × ${i.name}` : i.name)).join(" + ")}</p>
                  {typeof combo.saving_centimes === "number" && combo.saving_centimes > 0 && (
                    <p className="text-xs font-bold text-success">{t("extras.comboSaves", { saving: money(combo.saving_centimes, currency) })}</p>
                  )}
                  {combo.saving_centimes === 0 && <p className="text-xs font-bold text-warning">{t("extras.comboNoSaving")}</p>}
                </div>
                <span className="tl-num shrink-0 text-base font-extrabold text-ink">
                  {money(combo.price_centimes, currency)}
                </span>
                <ActionForm action={setComboActive} submitLabel={combo.active ? t("extras.hide") : t("extras.show")} quiet>
                  <input type="hidden" name="branch" value={branch.id} />
                  <input type="hidden" name="combo" value={combo.id} />
                  <input type="hidden" name="active" value={combo.active ? "0" : "1"} />
                </ActionForm>
              </li>
            ))}
          </ul>
        </section>
      </div>
      )}

      {!combosOnly && (
        <>

      <section aria-labelledby="dish-details" className="space-y-3">
        <div>
          <h2 id="dish-details" className="text-lg font-extrabold text-ink">{t("extras.dishDetailsTitle")}</h2>
          <p className="mt-0.5 text-sm text-ink-muted">{t("extras.dishDetailsDetail")}</p>
        </div>
        {categories.map((category) => (
          <div key={category.id} className="rounded-panel border bg-surface p-4">
            <details className="group/times">
              <summary className="flex cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1">
                <h3 className="text-[0.9375rem] font-extrabold text-ink">{category.name}</h3>
                <span className="text-xs text-ink-muted">{t("menu.dishCount", { count: category.items.length })}</span>
                <span className="min-w-0 flex-1 text-sm text-ink-muted">{servedLine(t, category.serving_times)}</span>
                <span className="rounded-lg px-2 py-1 text-xs font-semibold text-ink hover:bg-muted group-open/times:bg-muted">{t("extras.changeTimes")}</span>
              </summary>
              <div className="mt-3 rounded-xl bg-muted/60 p-3">
                <ServingTimesForm t={t} branchId={branch.id} target="categories" id={category.id} current={category.serving_times} />
              </div>
            </details>
            <ul className="mt-3 divide-y divide-line border-t border-line">
              {category.items.map((dish) => {
                const marks = [
                  ...dish.allergens.map((a) => t(`extras.allergen.${a.code}` as MessageKey)),
                  ...dish.dietary.map((a) => t(`extras.diet.${a.code}` as MessageKey)),
                ];
                return (
                  <li key={dish.id}>
                    <details className="group py-1">
                      <summary className="flex min-h-11 cursor-pointer list-none items-center gap-3 rounded-lg px-1 hover:bg-muted/60">
                        <span aria-hidden="true" className="text-ink-subtle transition-transform group-open:rotate-90">›</span>
                        <span className="font-bold text-ink">{dish.name}</span>
                        <span className="min-w-0 flex-1 truncate text-sm text-ink-muted">
                          {[
                            marks.length > 0 ? marks.join(" · ") : t("extras.noMarks"),
                            dish.own_serving_times.length > 0 ? t("extras.ownTimes") : null,
                            dish.photos.length > 0 ? t("extras.photoCount", { count: dish.photos.length }) : null,
                          ]
                            .filter(Boolean)
                            .join(" · ")}
                        </span>
                      </summary>
                      <div className="space-y-3 pb-3 pl-6 pt-1">
                <ActionForm action={saveMarks} submitLabel={t("common.save")} className="mt-2 space-y-2 text-sm">
                  <input type="hidden" name="branch" value={branch.id} />
                  <input type="hidden" name="item" value={dish.id} />
                  <fieldset>
                    <legend className="text-ink-muted">{t("extras.allergens")}</legend>
                    <div className="mt-1 flex flex-wrap gap-2">
                      {ALLERGENS.map((code) => (
                        <label key={code} className="flex items-center gap-1">
                          <input type="checkbox" name="allergens" value={code} defaultChecked={dish.allergens.some((a) => a.code === code)} />
                          {t(`extras.allergen.${code}`)}
                        </label>
                      ))}
                    </div>
                  </fieldset>
                  <fieldset>
                    <legend className="text-ink-muted">{t("extras.dietary")}</legend>
                    <div className="mt-1 flex flex-wrap gap-2">
                      {DIETARY.map((code) => (
                        <label key={code} className="flex items-center gap-1">
                          <input type="checkbox" name="dietary" value={code} defaultChecked={dish.dietary.some((a) => a.code === code)} />
                          {t(`extras.diet.${code}`)}
                        </label>
                      ))}
                    </div>
                  </fieldset>
                </ActionForm>

                <div className="mt-3">
                  <ServingTimesForm t={t} branchId={branch.id} target="items" id={dish.id} current={dish.own_serving_times} own />
                </div>

                <div className="mt-3 flex flex-wrap items-end gap-3">
                  {dish.photos.map((p) => (
                    <div key={p.id} className="flex flex-col items-start gap-1">
                      {p.url && (
                        // eslint-disable-next-line @next/next/no-img-element
                        <img src={p.url} alt={t("menu.photoAlt", { item: dish.name })} className="h-16 w-16 rounded-lg object-cover" />
                      )}
                      <ActionForm action={removePhoto} submitLabel={t("extras.removePhoto")} quiet>
                        <input type="hidden" name="branch" value={branch.id} />
                        <input type="hidden" name="photo" value={p.id} />
                      </ActionForm>
                    </div>
                  ))}
                  <ActionForm action={addPhoto} submitLabel={t("extras.addPhoto")} quiet>
                    <input type="hidden" name="branch" value={branch.id} />
                    <input type="hidden" name="item" value={dish.id} />
                    <input type="file" name="image" accept="image/jpeg,image/png,image/webp" aria-label={t("menu.photoOf", { item: dish.name })} className="text-sm" />
                  </ActionForm>
                </div>
                      </div>
                    </details>
                  </li>
                );
              })}
            </ul>
          </div>
        ))}
      </section>
        </>
      )}
    </>
  );
}

/** Days of the week and one time range; no day ticked means "all day". */
/** "Served whenever the branch is open" or "Served Mon, Sat 07:00 – 11:00". */
function servedLine(t: Translator, times: ServingTime[]): string {
  if (times.length === 0) return t("extras.servedAlways");
  const days = [...new Set(times.map((w) => w.weekday))].sort((a, b) => a - b).map((d) => t(`extras.day.${d}` as MessageKey));
  const first = times[0]!;
  return t("extras.servedOn", { days: days.join(", "), from: first.starts_at.slice(0, 5), until: first.ends_at.slice(0, 5) });
}

function ServingTimesForm({
  t,
  branchId,
  target,
  id,
  current,
  own = false,
}: {
  t: Translator;
  branchId: string;
  target: "categories" | "items";
  id: string;
  current: ServingTime[];
  own?: boolean;
}) {
  const days = new Set(current.map((w) => w.weekday));
  const first = current[0];

  return (
    <ActionForm action={saveServingTimes} submitLabel={t("extras.saveTimes")} quiet>
      <input type="hidden" name="branch" value={branchId} />
      <input type="hidden" name="target" value={target} />
      <input type="hidden" name="id" value={id} />
      <fieldset className="flex flex-wrap items-center gap-2">
        <legend className="mb-1 text-black/65">{own ? t("extras.ownTimes") : t("extras.categoryTimes")}</legend>
        {WEEKDAYS.map((d) => (
          <label key={d} className="flex items-center gap-1">
            <input type="checkbox" name="days" value={d} defaultChecked={days.has(d)} /> {t(`extras.day.${d}`)}
          </label>
        ))}
      </fieldset>
      <TimeField  name="starts_at" defaultValue={first?.starts_at ?? "07:00"} className="min-h-11 rounded-xl border border-black/15 bg-white px-2" aria-label={t("extras.from")} />
      <TimeField  name="ends_at" defaultValue={first?.ends_at ?? "11:00"} className="min-h-11 rounded-xl border border-black/15 bg-white px-2" aria-label={t("extras.until")} />
    </ActionForm>
  );
}
