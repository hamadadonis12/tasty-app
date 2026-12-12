/**
 * What the zone drawing tool's API answers (enterprise gaps A4). See
 * ZoneController and ZonePreviewController in the API.
 */
import type { PolygonGeometry } from "./zones-geo";

export type ZoneCity = { id: string; name: string };

export type ZoneListItem = {
  id: string;
  name: string;
  active: boolean;
  city: ZoneCity | null;
  cell_count: number;
  branch_count: number;
  version_in_use: number | null;
  latest_version: number | null;
  drawn: boolean;
};

export type ZoneList = {
  zones: ZoneListItem[];
  cities: (ZoneCity & { active: boolean; centre: { lat: number; lng: number } })[];
};

export type ZoneVersionRow = {
  id: string;
  version: number;
  status: "draft" | "active" | "retired";
  cell_count: number;
  h3_resolution: number;
  note: string | null;
  saved_by: string | null;
  saved_at: string | null;
  activated_by: string | null;
  activated_at: string | null;
};

export type ZoneBranch = {
  id: string;
  name: string;
  restaurant: string | null;
  lat: number;
  lng: number;
  status: string;
  in_this_zone: boolean;
  zone_name: string | null;
};

export type ZoneDetail = {
  id: string;
  name: string;
  active: boolean;
  city: ZoneCity | null;
  centre: { lat: number; lng: number } | null;
  cell_count: number;
  version_in_use: { id: string; version: number; geometry: PolygonGeometry | null } | null;
  latest_version: { id: string; version: number; status: ZoneVersionRow["status"]; geometry: PolygonGeometry | null } | null;
  history: ZoneVersionRow[];
  branches: ZoneBranch[];
};

export type ZoneReach = {
  addresses: { count: number; by_commune: { commune: string; count: number }[]; sample: { lat: number; lng: number }[] };
  branches: { id: string; name: string; restaurant: string | null; zone_id: string | null; zone_name: string | null }[];
};

export type ZonePreview = ZoneReach & {
  geometry: PolygonGeometry;
  cell_count: number;
  resolution: number;
  vertex_count: number;
  overlaps: { id: string; name: string; shared_cells: number }[];
  change: { cells_added: number; cells_removed: number; addresses_lost: number } | null;
  points: { lat: number; lng: number; inside: boolean }[];
};

export type ZoneImpact = ZoneReach & {
  cell_count: number;
  fee_rule: {
    source: "zone" | "default" | "none";
    id: string | null;
    name: string | null;
    base_fee_centimes: number | null;
    per_ring_centimes: number | null;
    minimum_order_centimes: number | null;
    currency: string | null;
  };
};

export type ZoneFeature = {
  type: "Feature";
  geometry: PolygonGeometry;
  properties: { id: string; name: string; active: boolean; version: number; version_status: string };
};
