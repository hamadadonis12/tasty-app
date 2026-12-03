import { ActionForm } from "@/components/action-form";
import { Card, Empty, ErrorPanel, Pill, ReadOnlyNotice } from "@/components/ui";
import { ApiError, api, money } from "@/lib/api";
import { addPhoto, removePhoto, saveCombo, saveMarks, saveServingTimes, setComboActive } from "@/lib/catalogue-actions";
import { ALLERGENS, DIETARY, type Combo, type MenuCategory, type ServingTime } from "@/lib/catalogue-types";
import { getT } from "@/lib/i18n/server";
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
export default async function MenuExtrasPage() {
  const t = await getT();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll || branch.id === "") {
    return (
      <>
        <h1 className="text-xl font-semibold">{t("extras.title")}</h1>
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

  return (
    <>
      <h1 className="text-xl font-semibold">{t("extras.title")}</h1>
      <p className="text-sm text-black/70">{t("extras.intro")}</p>

      <Card title={t("extras.combos")}>
        {combos.length === 0 && <Empty title={t("extras.noCombos")} />}
        <ul className="space-y-3">
          {combos.map((combo) => (
            <li key={combo.id} className="rounded-xl border border-black/10 p-3">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-semibold">
                  {combo.name} · {money(combo.price_centimes, currency)} {!combo.active && <Pill tone="warn">{t("extras.hidden")}</Pill>}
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
        <ActionForm action={saveCombo} submitLabel={t("extras.addCombo")} className="space-y-2 text-sm">
          <input type="hidden" name="branch" value={branch.id} />
          <div className="flex flex-wrap gap-2">
            <label className="flex flex-col">
              <span className="text-black/65">{t("extras.comboName")}</span>
              <input name="name" required maxLength={120} className="min-h-11 rounded-xl border border-black/15 bg-white px-3" />
            </label>
            <label className="flex flex-col">
              <span className="text-black/65">{t("extras.bundlePrice", { currency })}</span>
              <input name="price" required inputMode="decimal" className="min-h-11 rounded-xl border border-black/15 bg-white px-3" />
            </label>
          </div>
          <fieldset>
            <legend className="text-black/65">{t("extras.comboDishes")}</legend>
            <div className="mt-1 flex flex-wrap gap-2">
              {dishes.map((d) => (
                <label key={d.id} className="flex min-h-11 items-center gap-2 rounded-xl border border-black/10 px-3">
                  <input type="checkbox" name="items" value={d.id} /> {d.name}
                </label>
              ))}
            </div>
          </fieldset>
        </ActionForm>
      </Card>

      {categories.map((category) => (
        <Card key={category.id} title={category.name}>
          <ServingTimesForm t={t} branchId={branch.id} target="categories" id={category.id} current={category.serving_times} />
          <ul className="mt-4 space-y-4">
            {category.items.map((dish) => (
              <li key={dish.id} className="rounded-xl border border-black/10 p-3">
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
                        <img src={p.url} alt="" className="h-16 w-16 rounded-lg object-cover" />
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
                    <input type="file" name="image" accept="image/jpeg,image/png,image/webp" className="text-sm" />
                  </ActionForm>
                </div>
              </li>
            ))}
          </ul>
        </Card>
      ))}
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
