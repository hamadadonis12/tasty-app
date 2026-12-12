import { formatFrancs, toCentimes } from "./price-input";
import type { Availability, BulkEdit } from "./portal-types";

/**
 * The menu table (restaurant portal, "Menu table"): one row per dish, edited
 * in place, sent together. Only what changed is sent, so two people editing
 * different dishes do not undo each other.
 */
export type TableRow = {
  id: string;
  name: string;
  categoryId: string;
  price: string;
  availability: Availability;
  imageUrl: string | null;
};

export type SourceDish = {
  id: string;
  name: string;
  price_centimes: number;
  availability: Availability;
  image_url: string | null;
  image_variants?: { thumb: string | null; medium: string | null } | null;
};

/** Rows from the menu, as the API sends it. */
export function rowsFrom(categories: { id: string; items: SourceDish[] }[]): TableRow[] {
  return categories.flatMap((category) =>
    category.items.map((item) => ({
      id: item.id,
      name: item.name,
      categoryId: category.id,
      price: formatFrancs(item.price_centimes),
      availability: item.availability,
      // The square thumbnail when the server has made one.
      imageUrl: item.image_variants?.thumb ?? item.image_url,
    })),
  );
}

/** What changed, row by row; a price that is not a number is sent as -1 so the API names the row. */
export function editsBetween(before: TableRow[], after: TableRow[]): BulkEdit[] {
  const original = new Map(before.map((row) => [row.id, row]));
  const edits: BulkEdit[] = [];

  for (const row of after) {
    const was = original.get(row.id);
    if (!was) continue;
    const edit: BulkEdit = { id: row.id };

    if (row.price !== was.price) edit.price_centimes = toCentimes(row.price) ?? -1;
    if (row.availability !== was.availability) edit.availability = row.availability;
    if (row.categoryId !== was.categoryId) edit.category_id = row.categoryId;

    if (Object.keys(edit).length > 1) edits.push(edit);
  }

  return edits;
}

/** Set one field on many rows at once (the "for the selected dishes" bar). */
export function applyToSelected(rows: TableRow[], selected: Set<string>, change: Partial<Pick<TableRow, "availability" | "categoryId">> & { pricePercent?: number }): TableRow[] {
  return rows.map((row) => {
    if (!selected.has(row.id)) return row;
    const next = { ...row };
    if (change.availability) next.availability = change.availability;
    if (change.categoryId) next.categoryId = change.categoryId;
    if (change.pricePercent !== undefined) {
      const cents = toCentimes(row.price);
      if (cents !== null) next.price = formatFrancs(Math.max(0, Math.round((cents * (100 + change.pricePercent)) / 100)));
    }
    return next;
  });
}
