/**
 * Which column of the live order board an order sits in.
 *
 * Only for the look of the Orders page: the stages an order may move to
 * still come from the API with each order (`available_stages`).
 *
 * - New: placed, waiting for the kitchen to accept it.
 * - Preparing: accepted or being cooked.
 * - Ready: cooked, waiting at the counter (with or without a driver on the way).
 * - Out for delivery: the driver has it.
 */
export const BOARD_COLUMNS = ["new", "preparing", "ready", "out"] as const;

export type BoardColumn = (typeof BOARD_COLUMNS)[number];

const COLUMN_OF: Record<string, BoardColumn> = {
  placed: "new",
  accepted: "preparing",
  preparing: "preparing",
  ready: "ready",
  dispatched: "ready",
  picked_up: "out",
};

export function boardColumn(status: string): BoardColumn | null {
  return COLUMN_OF[status] ?? null;
}

/** Orders split into the board's columns, oldest first in each. Unknown stages are left out of the columns and returned apart. */
export function groupForBoard<T extends { status: string; placed_at: string | null }>(
  orders: T[],
): { columns: Record<BoardColumn, T[]>; other: T[] } {
  const columns: Record<BoardColumn, T[]> = { new: [], preparing: [], ready: [], out: [] };
  const other: T[] = [];

  for (const order of orders) {
    const column = boardColumn(order.status);
    if (column) columns[column].push(order);
    else other.push(order);
  }

  for (const column of BOARD_COLUMNS) {
    columns[column].sort((a, b) => (a.placed_at ?? "").localeCompare(b.placed_at ?? ""));
  }

  return { columns, other };
}
