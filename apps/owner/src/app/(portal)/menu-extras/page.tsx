import { MenuTabs } from "@/components/menu-tabs";
import { ActionForm } from "@/components/action-form";
import { Card, Empty, ErrorPanel, Pill, ReadOnlyNotice, PageHeader } from "@/components/ui";
import { ApiError, api, money } from "@/lib/api";
import { addPhoto, removePhoto, saveMarks, saveServingTimes, setComboActive } from "@/lib/catalogue-actions";
import { ComboForm } from "@/components/combo-form";
import { ALLERGENS, DIETARY, type Combo, type MenuCategory, type ServingTime } from "@/lib/catalogue-types";
import { getT } from "@/lib/i18n/server";
import type { ModifierGroup } from "@/lib/types";
import type { Translator } from "@/lib/i18n/translate";
import { ownedRestaurants, selectedBranch } from "@/lib/session";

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
  type Group = { name: string; choices: string; rule: string; dishes: { id: string; name: string }[] };
  const groups = new Map<string, Group>();
  for (const dish of dishes) {
    for (const group of (dish as { modifier_groups?: ModifierGroup[] }).modifier_groups ?? []) {
      const choices = group.modifiers
        .map((m) => (m.price_delta_centimes > 0 ? `${m.name} (+${money(m.price_delta_centimes, currency)})` : m.name))
        .join(", ");
      const key = `${group.name.toLowerCase()}|${choices}`;
      const rule =
        group.min_select === group.max_select
          ? t("extras.pickExactly", { count: group.max_select })
          : group.min_select > 0
            ? t("extras.pickBetween", { min: group.min_select, max: group.max_select })
            : t("extras.pickUpTo", { count: group.max_select });
      const entry: Group = groups.get(key) ?? { name: group.name, choices, rule: group.required ? `${rule}, ${t("extras.required")}` : rule, dishes: [] };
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
      <section aria-labelledby="option-groups" className="overflow-hidden rounded-panel border bg-surface">
        <div className="px-5 pb-3 pt-5">
          <h2 id="option-groups" className="text-[1.0625rem] font-semibold text-ink">
            {t("extras.optionsTitle")}
          </h2>
          <p className="mt-0.5 text-sm text-ink-muted">{t("extras.optionsDetail")}</p>
        </div>
        {groups.size === 0 ? (
          <p className="px-5 pb-5 text-sm text-ink-muted">{t("extras.noOptions")}</p>
        ) : (
          <table className="tl-table">
            <thead>
              <tr>
                <th scope="col">{t("extras.colGroup")}</th>
                <th scope="col">{t("extras.colChoices")}</th>
                <th scope="col">{t("extras.colRule")}</th>
                <th scope="col">{t("extras.colUsed")}</th>
                <th scope="col" />
              </tr>
            </thead>
            <tbody>
              {[...groups.values()].map((g) => (
                <tr key={`${g.name}-${g.choices}`}>
                  <td className="font-semibold">{g.name}</td>
                  <td className="text-ink-muted">{g.choices}</td>
                  <td className="text-ink-muted">{g.rule}</td>
                  <td title={g.dishes.map((d) => d.name).join(", ")}>{t("extras.onDishes", { count: g.dishes.length })}</td>
                  <td className="text-right">
                    <a href={`/menu?dish=${g.dishes[0]?.id ?? ""}`} className="inline-flex min-h-9 items-center rounded-control border border-line-strong px-3 text-sm font-semibold hover:bg-muted">
                      {t("extras.edit")}
                    </a>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>

        </>
      )}

      {combosOnly && (
      <Card title={t("extras.combos")}>
        {combos.length === 0 && <Empty title={t("extras.noCombos")} />}
        <ul className="space-y-3">
          {combos.map((combo) => (
            <li key={combo.id} className="rounded-xl border border-line p-3">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-semibold">
                  {combo.name} · {money(combo.price_centimes, currency)} {!combo.active && <Pill tone="warn">{t("extras.hidden")}</Pill>}
                  {typeof combo.saving_centimes === "number" && combo.saving_centimes > 0 && (
                    <Pill tone="good">{t("extras.comboSaves", { saving: money(combo.saving_centimes, currency) })}</Pill>
                  )}
                  {combo.saving_centimes === 0 && <Pill tone="warn">{t("extras.comboNoSaving")}</Pill>}
                </span>
                <ActionForm action={setComboActive} submitLabel={combo.active ? t("extras.hide") : t("extras.show")} quiet>
                  <input type="hidden" name="branch" value={branch.id} />
                  <input type="hidden" name="combo" value={combo.id} />
                  <input type="hidden" name="active" value={combo.active ? "0" : "1"} />
                </ActionForm>
              </div>
              <p className="text-sm text-black/70">{combo.items.map((i) => (i.quantity > 1 ? `${i.quantity} × ${i.name}` : i.name)).join(" + ")}</p>
            </li>
          ))}
        </ul>
        <h3 className="mt-4 text-sm font-semibold">{t("extras.newCombo")}</h3>
        <ComboForm
          branchId={branch.id}
          currency={currency}
          dishes={dishes.map((d) => ({ id: d.id, name: d.name, price_centimes: d.price_centimes }))}
        />
      </Card>
      )}

      {!combosOnly && (
        <>

      {categories.map((category) => (
        <Card key={category.id} title={category.name}>
          <ServingTimesForm t={t} branchId={branch.id} target="categories" id={category.id} current={category.serving_times} />
          <ul className="mt-4 space-y-4">
            {category.items.map((dish) => (
              <li key={dish.id} className="rounded-xl border border-line p-3">
                <p className="font-semibold">{dish.name}</p>

                <ActionForm action={saveMarks} submitLabel={t("common.save")} className="mt-2 space-y-2 text-sm">
                  <input type="hidden" name="branch" value={branch.id} />
                  <input type="hidden" name="item" value={dish.id} />
                  <fieldset>
                    <legend className="text-black/65">{t("extras.allergens")}</legend>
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
                    <legend className="text-black/65">{t("extras.dietary")}</legend>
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
              </li>
            ))}
          </ul>
        </Card>
      ))}
        </>
      )}
    </>
  );
}

/** Days of the week and one time range; no day ticked means "all day". */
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
      <input type="time" name="starts_at" defaultValue={first?.starts_at ?? "07:00"} className="min-h-11 rounded-xl border border-black/15 bg-white px-2" aria-label={t("extras.from")} />
      <input type="time" name="ends_at" defaultValue={first?.ends_at ?? "11:00"} className="min-h-11 rounded-xl border border-black/15 bg-white px-2" aria-label={t("extras.until")} />
    </ActionForm>
  );
}
