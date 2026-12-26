import { redirect } from "next/navigation";
import type { Metadata } from "next";

import { LiveBoard } from "@/components/live-board";
import { api } from "@/lib/api";
import { mapTiles } from "@/lib/map-tiles";
import { currentFleet } from "@/lib/session";
import type { LiveSnapshot } from "@/lib/types";

export const metadata: Metadata = { title: "Live" };

/** The live map: the first picture comes with the page, the board refreshes itself. */
export default async function LivePage() {
  const me = await currentFleet();
  if (me.role === "accountant") redirect("/money");
  const initial = await api<LiveSnapshot>("/fleet/live").catch(() => null);
  const { tileUrl, attribution } = mapTiles();

  return <LiveBoard initial={initial} me={me} tileUrl={tileUrl} attribution={attribution} />;
}
