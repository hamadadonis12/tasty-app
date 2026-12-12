"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { PolygonGeometry } from "./zones-geo";
import type { ZoneDetail, ZonePreview } from "./zones-types";

/**
 * The zone drawing tool's actions (enterprise gaps A4). Server actions, so
 * the administrator's token stays on the server. Each returns a sentence
 * instead of throwing, so the API's reason for refusing a shape ("the
 * outline crosses itself") is shown beside the map.
 */
export type ZoneResult<T = undefined> = { ok: true; message: string; data: T } | { ok: false; message: string };

async function failure(error: unknown): Promise<{ ok: false; message: string }> {
  const t = await getT();

  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }

  return { ok: false, message: t("ops.failed") };
}

/** One key per click: a double click saves once (see network-actions.ts). */
function keyFor(path: string, body: unknown, clickId: string | undefined): string {
  const click = clickId && /^[A-Za-z0-9-]{8,64}$/.test(clickId) ? clickId : randomUUID();
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${click}`).digest("hex").slice(0, 64);
}

const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

function id(value: string): string {
  if (!uuid.test(value)) throw new ApiError("VALIDATION_FAILED", "Invalid id", 422);
  return value;
}

/** What a shape would do. Saves nothing. */
export async function previewZone(input: {
  geometry: PolygonGeometry;
  cityId?: string;
  zoneId?: string;
  points?: { lat: number; lng: number }[];
}): Promise<ZoneResult<ZonePreview>> {
  try {
    const data = await api<ZonePreview>("/admin/zones/preview", {
      method: "POST",
      body: {
        geometry: input.geometry,
        city_id: input.zoneId ? undefined : input.cityId && id(input.cityId),
        zone_id: input.zoneId && id(input.zoneId),
        points: input.points ?? [],
      },
    });
    return { ok: true, message: "", data };
  } catch (error) {
    return await failure(error);
  }
}

/** A new zone: saved as version 1, switched off until activated. */
export async function createZone(input: {
  name: string;
  cityId: string;
  geometry: PolygonGeometry;
  note?: string;
  clickId?: string;
}): Promise<ZoneResult<ZoneDetail>> {
  const t = await getT();
  const name = input.name.trim();
  if (name.length < 2) return { ok: false, message: t("zones.needName") };

  try {
    const body = { name, city_id: id(input.cityId), geometry: input.geometry, note: input.note?.trim() || null };
    const data = await api<ZoneDetail>("/admin/zones", { method: "POST", body, idempotencyKey: keyFor("zones", body, input.clickId) });
    revalidatePath("/zones");
    return { ok: true, message: t("zones.created"), data };
  } catch (error) {
    return await failure(error);
  }
}

/** Save an edited shape as a new draft version. */
export async function saveZoneVersion(input: {
  zoneId: string;
  geometry: PolygonGeometry;
  note?: string;
  clickId?: string;
}): Promise<ZoneResult<ZoneDetail>> {
  const t = await getT();
  try {
    const path = `/admin/zones/${id(input.zoneId)}/versions`;
    const body = { geometry: input.geometry, note: input.note?.trim() || null };
    const data = await api<ZoneDetail>(path, { method: "POST", body, idempotencyKey: keyFor(path, body, input.clickId) });
    revalidatePath(`/zones/${input.zoneId}`);
    return { ok: true, message: t("zones.versionSaved", { version: data.latest_version?.version ?? "" }), data };
  } catch (error) {
    return await failure(error);
  }
}

/** Put a version in use (the zone switches on), or switch the zone off. */
export async function activateZoneVersion(input: { zoneId: string; versionId: string; reason?: string }): Promise<ZoneResult<ZoneDetail>> {
  const t = await getT();
  try {
    const data = await api<ZoneDetail>(`/admin/zones/${id(input.zoneId)}/versions/${id(input.versionId)}/activate`, {
      method: "POST",
      body: { reason: input.reason?.trim() || null },
    });
    revalidatePath("/zones");
    revalidatePath(`/zones/${input.zoneId}`);
    return { ok: true, message: t("zones.activated", { version: data.version_in_use?.version ?? "" }), data };
  } catch (error) {
    return await failure(error);
  }
}

export async function deactivateZone(input: { zoneId: string; reason?: string }): Promise<ZoneResult<ZoneDetail>> {
  const t = await getT();
  try {
    const data = await api<ZoneDetail>(`/admin/zones/${id(input.zoneId)}/deactivate`, {
      method: "POST",
      body: { reason: input.reason?.trim() || null },
    });
    revalidatePath("/zones");
    revalidatePath(`/zones/${input.zoneId}`);
    return { ok: true, message: t("zones.deactivated"), data };
  } catch (error) {
    return await failure(error);
  }
}

export async function renameZone(input: { zoneId: string; name: string }): Promise<ZoneResult<ZoneDetail>> {
  const t = await getT();
  const name = input.name.trim();
  if (name.length < 2) return { ok: false, message: t("zones.needName") };
  try {
    const data = await api<ZoneDetail>(`/admin/zones/${id(input.zoneId)}`, { method: "PATCH", body: { name } });
    revalidatePath("/zones");
    return { ok: true, message: t("zones.renamed"), data };
  } catch (error) {
    return await failure(error);
  }
}

/** Exactly which branches deliver within the zone. */
export async function setZoneBranches(input: { zoneId: string; branchIds: string[] }): Promise<ZoneResult<ZoneDetail>> {
  const t = await getT();
  try {
    const data = await api<ZoneDetail>(`/admin/zones/${id(input.zoneId)}/branches`, {
      method: "PUT",
      body: { branch_ids: input.branchIds.map(id) },
    });
    revalidatePath(`/zones/${input.zoneId}`);
    return { ok: true, message: t("zones.branchesSaved"), data };
  } catch (error) {
    return await failure(error);
  }
}
