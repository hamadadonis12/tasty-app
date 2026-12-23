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

/**
 * An order still open this long after it was placed is stuck (an old test
 * order, a delivery nobody closed). It is taken off the lanes, where its
 * clock would read hundreds of hours and push today's tickets down, and
 * listed apart so someone finishes or cancels it.
 */
export const STUCK_AFTER_HOURS = 24;

export function isStuck(placedAt: string | null, nowMs: number): boolean {
  if (!placedAt) return false;
  const placed = new Date(placedAt).getTime();
  return Number.isFinite(placed) && nowMs - placed >= STUCK_AFTER_HOURS * 3_600_000;
}

/** Orders split into the board's columns, oldest first in each. Unknown stages are left out of the columns and returned apart; orders open for more than a day are returned apart as stuck. */
export function groupForBoard<T extends { status: string; placed_at: string | null }>(
  orders: T[],
  nowMs: number = Date.now(),
): { columns: Record<BoardColumn, T[]>; other: T[]; stuck: T[] } {
  const columns: Record<BoardColumn, T[]> = { new: [], preparing: [], ready: [], out: [] };
  const other: T[] = [];
  const stuck: T[] = [];

  for (const order of orders) {
    if (isStuck(order.placed_at, nowMs)) {
      stuck.push(order);
      continue;
    }
    const column = boardColumn(order.status);
    if (column) columns[column].push(order);
    else other.push(order);
  }

  for (const column of BOARD_COLUMNS) {
    columns[column].sort((a, b) => (a.placed_at ?? "").localeCompare(b.placed_at ?? ""));
  }

  return { columns, other, stuck };
}
