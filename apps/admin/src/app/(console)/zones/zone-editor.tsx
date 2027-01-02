"use client";

import { useMemo, useRef, useState, useTransition } from "react";
import { useRouter } from "next/navigation";

import { useT } from "@/components/i18n-provider";
import { createZone, previewZone, saveZoneVersion } from "@/lib/zones-actions";
import {
  crossesItself,
  fromGeoJson,
  parsePoint,
  readGeoJson,
  toGeoJson,
  type LatLng,
} from "@/lib/zones-geo";
import type {
  ZoneBranch,
  ZoneDetail,
  ZoneFeature,
  ZonePreview,
} from "@/lib/zones-types";

import { ZoneMap, type ZoneMapMode } from "./zone-map";

/**
 * Drawing and checking a zone's shape (enterprise gaps A4).
 *
 * Draw or import an outline, press Preview to see what it would do (map
 * cells, overlaps with other zones, addresses and branches inside, test
 * points), then save it. Saving a new zone creates version 1; saving an edit
 * creates the next version. Neither changes what customers see: a version is
 * put in use from the history beside the map.
 */
type Props = {
  tileUrl: string;
  attribution: string;
  others: ZoneFeature[];
} & (
  | {
      kind: "create";
      cities: {
        id: string;
        name: string;
        centre: { lat: number; lng: number };
      }[];
      cityId: string;
    }
  | { kind: "edit"; zone: ZoneDetail }
);

const box = "rounded-lg border border-black/20 px-2 py-1 text-sm";
const button =
  "rounded-lg border border-black/20 px-3 py-1.5 text-xs font-semibold disabled:opacity-50";
const active = "bg-ink text-surface border-ink";

export function ZoneEditor(props: Props) {
  const t = useT();
  const router = useRouter();
  const editing = props.kind === "edit" ? props.zone : null;
  const startShape = editing?.latest_version?.geometry
    ? fromGeoJson(editing.latest_version.geometry)
    : { outline: [], holes: [] };

  const [outline, setOutline] = useState<LatLng[]>(startShape.outline);
  const [holes, setHoles] = useState<LatLng[][]>(startShape.holes);
  const [mode, setMode] = useState<ZoneMapMode>(editing ? "view" : "draw");
  const [name, setName] = useState("");
  const [cityId, setCityId] = useState(
    props.kind === "create" ? props.cityId : (editing?.city?.id ?? ""),
  );
  const [note, setNote] = useState("");
  const [preview, setPreview] = useState<ZonePreview | null>(null);
  const [testPoints, setTestPoints] = useState<LatLng[]>([]);
  const [typedPoint, setTypedPoint] = useState("");
  const [message, setMessage] = useState<{ ok: boolean; text: string } | null>(
    null,
  );
  const [fitKey, setFitKey] = useState(0);
  const [pending, startTransition] = useTransition();
  const clickId = useRef(crypto.randomUUID());
  const file = useRef<HTMLInputElement | null>(null);

  const centre =
    props.kind === "create"
      ? (props.cities.find((c) => c.id === cityId)?.centre ?? {
          lat: -4.3217,
          lng: 15.3125,
        })
      : (editing?.centre ?? { lat: -4.3217, lng: 15.3125 });

  const crossing = outline.length >= 4 && crossesItself(outline);
  const drawable = outline.length >= 3 && !crossing;

  const others = useMemo(
    () =>
      props.others
        .filter((f) => f.properties.id !== editing?.id)
        .map((f) => ({
          name: f.properties.name,
          geometry: f.geometry,
          active: f.properties.active,
        })),
    [props.others, editing?.id],
  );

  const branches = useMemo(
    () =>
      (editing?.branches ?? ([] as ZoneBranch[])).map((b) => ({
        name: b.restaurant ? `${b.restaurant} - ${b.name}` : b.name,
        lat: b.lat,
        lng: b.lng,
        inZone: b.in_this_zone,
      })),
    [editing?.branches],
  );

  const labels = useMemo(
    () => ({
      removeCorner: t("zones.removeCornerHint"),
      addCorner: t("zones.addCornerHint"),
    }),
    [t],
  );

  // A change to the shape makes the last preview out of date.
  const changeOutline = (next: LatLng[]) => {
    setOutline(next);
    setPreview(null);
    setMessage(null);
  };

  const runPreview = () => {
    if (!drawable) return;
    startTransition(async () => {
      const result = await previewZone({
        geometry: toGeoJson(outline, holes),
        cityId: editing ? undefined : cityId,
        zoneId: editing?.id,
        points: testPoints.map(([lat, lng]) => ({ lat, lng })),
      });
      if (result.ok) {
        setPreview(result.data);
        setMessage(null);
      } else {
        setPreview(null);
        setMessage({ ok: false, text: result.message });
      }
    });
  };

  const save = () => {
    if (!drawable) return;
    startTransition(async () => {
      const geometry = toGeoJson(outline, holes);
      if (props.kind === "create") {
        const result = await createZone({
          name,
          cityId,
          geometry,
          note,
          clickId: clickId.current,
        });
        if (result.ok) {
          router.push(`/zones/${result.data.id}`);
          return;
        }
        setMessage({ ok: false, text: result.message });
        return;
      }

      const result = await saveZoneVersion({
        zoneId: editing!.id,
        geometry,
        note,
        clickId: clickId.current,
      });
      setMessage({ ok: result.ok, text: result.message });
      if (result.ok) {
        clickId.current = crypto.randomUUID();
        setNote("");
        router.refresh();
      }
    });
  };

  const importFile = async (chosen: File | undefined) => {
    if (!chosen) return;
    const result = readGeoJson(await chosen.text());
    if (!result.ok) {
      setMessage({ ok: false, text: t(`zones.import.${result.problem}`) });
      return;
    }
    const shape = fromGeoJson(result.geometry);
    setOutline(shape.outline);
    setHoles(shape.holes);
    setPreview(null);
    if (result.name && props.kind === "create" && name === "")
      setName(result.name);
    setMode("edit");
    setFitKey((k) => k + 1);
    setMessage({
      ok: true,
      text: t("zones.import.done", { count: shape.outline.length }),
    });
  };

  const exportDrawing = () => {
    const blob = new Blob(
      [
        JSON.stringify(
          {
            type: "Feature",
            properties: { name: editing?.name ?? name },
            geometry: toGeoJson(outline, holes),
          },
          null,
          2,
        ),
      ],
      {
        type: "application/geo+json",
      },
    );
    const link = document.createElement("a");
    link.href = URL.createObjectURL(blob);
    link.download = `${(editing?.name ?? name ?? "zone").replace(/[^A-Za-z0-9-]+/g, "-") || "zone"}.geojson`;
    link.click();
    URL.revokeObjectURL(link.href);
  };

  const addTypedPoint = () => {
    const point = parsePoint(typedPoint);
    if (!point) {
      setMessage({ ok: false, text: t("zones.badPoint") });
      return;
    }
    setTestPoints((points) => [...points, point]);
    setTypedPoint("");
    setPreview(null);
  };

  const shownTestPoints = testPoints.map(([lat, lng], i) => ({
    lat,
    lng,
    inside: preview?.points[i]?.inside ?? null,
  }));

  return (
    <div className="space-y-4">
      {props.kind === "create" && (
        <div className="flex flex-wrap items-end gap-3">
          <label className="text-sm">
            <span className="block text-xs text-black/65">
              {t("zones.name")}
            </span>
            <input
              value={name}
              onChange={(e) => setName(e.target.value)}
              maxLength={120}
              className={box}
              required
            />
          </label>
          <label className="text-sm">
            <span className="block text-xs text-black/65">
              {t("zones.city")}
            </span>
            <select
              value={cityId}
              onChange={(e) => {
                setCityId(e.target.value);
                setFitKey((k) => k + 1);
                setPreview(null);
                // Reload so the other zones drawn in grey are that city's.
                router.replace(`/zones/new?city=${e.target.value}`);
              }}
              className={box}
            >
              {props.cities.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
        </div>
      )}

      <div
        className="flex flex-wrap items-center gap-2"
        role="toolbar"
        aria-label={t("zones.tools")}
      >
        <button
          type="button"
          className={`${button} ${mode === "draw" ? active : ""}`}
          onClick={() => setMode("draw")}
        >
          {t("zones.modeDraw")}
        </button>
        <button
          type="button"
          className={`${button} ${mode === "edit" ? active : ""}`}
          onClick={() => setMode("edit")}
          disabled={outline.length < 3}
        >
          {t("zones.modeEdit")}
        </button>
        <button
          type="button"
          className={`${button} ${mode === "test" ? active : ""}`}
          onClick={() => setMode("test")}
        >
          {t("zones.modeTest")}
        </button>
        <button
          type="button"
          className={`${button} ${mode === "view" ? active : ""}`}
          onClick={() => setMode("view")}
        >
          {t("zones.modeView")}
        </button>
        <span className="mx-1 h-5 w-px bg-black/15" />
        <button
          type="button"
          className={button}
          onClick={() => changeOutline(outline.slice(0, -1))}
          disabled={outline.length === 0}
        >
          {t("zones.undoCorner")}
        </button>
        <button
          type="button"
          className={button}
          onClick={() => {
            changeOutline([]);
            setHoles([]);
            setMode("draw");
          }}
          disabled={outline.length === 0}
        >
          {t("zones.clear")}
        </button>
        {holes.length > 0 && (
          <button
            type="button"
            className={button}
            onClick={() => {
              setHoles([]);
              setPreview(null);
            }}
          >
            {t("zones.removeHoles", { count: holes.length })}
          </button>
        )}
        <span className="mx-1 h-5 w-px bg-black/15" />
        <button
          type="button"
          className={button}
          onClick={() => file.current?.click()}
        >
          {t("zones.importGeoJson")}
        </button>
        <input
          ref={file}
          type="file"
          accept=".geojson,.json,application/geo+json,application/json"
          className="hidden"
          onChange={(e) => {
            void importFile(e.target.files?.[0]);
            e.target.value = "";
          }}
        />
        <button
          type="button"
          className={button}
          onClick={exportDrawing}
          disabled={outline.length < 3}
        >
          {t("zones.exportDrawing")}
        </button>
      </div>

      <p className="text-xs text-black/65">{t(`zones.hint.${mode}`)}</p>

      <ZoneMap
        tileUrl={props.tileUrl}
        attribution={props.attribution}
        centre={centre}
        outline={outline}
        holes={holes}
        mode={mode}
        onOutlineChange={changeOutline}
        onTestPoint={(point) => {
          setTestPoints((points) => [...points, point]);
          setPreview(null);
        }}
        others={others}
        branches={branches}
        samples={preview?.addresses.sample ?? []}
        testPoints={shownTestPoints}
        fitKey={fitKey}
        labels={labels}
      />

      <div className="flex flex-wrap items-center gap-2 text-sm">
        <span>{t("zones.corners", { count: outline.length })}</span>
        {crossing && (
          <span
            role="alert"
            className="rounded-full bg-red-100 px-2 py-0.5 text-xs text-red-900"
          >
            {t("zones.crossing")}
          </span>
        )}
        {/* Only while trying addresses: a click on the map adds one, or paste a pin's position. */}
        {mode === "test" && (
          <>
            <label className="flex items-center gap-1">
              <span className="sr-only">{t("zones.testPoint")}</span>
              <input
                value={typedPoint}
                onChange={(e) => setTypedPoint(e.target.value)}
                placeholder={t("zones.testPointPlaceholder")}
                className={`${box} w-80`}
              />
            </label>
            <button type="button" className={button} onClick={addTypedPoint}>
              {t("zones.addTestPoint")}
            </button>
          </>
        )}
        {testPoints.length > 0 && (
          <button
            type="button"
            className={button}
            onClick={() => {
              setTestPoints([]);
              setPreview(null);
            }}
          >
            {t("zones.clearTestPoints")}
          </button>
        )}
      </div>

      <div className="flex flex-wrap items-end gap-2">
        <button
          type="button"
          className={`${button} ${active}`}
          onClick={runPreview}
          disabled={!drawable || pending}
        >
          {pending ? t("zones.working") : t("zones.preview")}
        </button>
        <label className="text-sm">
          <span className="block text-xs text-black/65">{t("zones.note")}</span>
          <input
            value={note}
            onChange={(e) => setNote(e.target.value)}
            maxLength={500}
            className={`${box} w-72`}
          />
        </label>
        <button
          type="button"
          className={`${button} bg-amber-600 text-white border-amber-600`}
          onClick={save}
          disabled={
            !drawable ||
            pending ||
            preview === null ||
            (props.kind === "create" && name.trim().length < 2)
          }
          title={preview === null ? t("zones.previewFirst") : undefined}
        >
          {props.kind === "create"
            ? t("zones.saveNew")
            : t("zones.saveVersion")}
        </button>
        {preview === null && drawable && (
          <span className="text-xs text-black/65">
            {t("zones.previewFirst")}
          </span>
        )}
      </div>

      {message && (
        <p
          role="status"
          className={
            message.ok ? "text-sm text-emerald-800" : "text-sm text-red-800"
          }
        >
          {message.text}
        </p>
      )}

      {preview && <PreviewPanel preview={preview} />}
    </div>
  );
}

function PreviewPanel({ preview }: { preview: ZonePreview }) {
  const t = useT();

  return (
    <section
      className="rounded-2xl border border-black/10 bg-surface p-4 text-sm"
      aria-label={t("zones.previewTitle")}
      data-testid="zone-preview"
    >
      <h3 className="mb-2 font-semibold">{t("zones.previewTitle")}</h3>
      <ul className="space-y-1">
        <li>
          {t("zones.cells", {
            count: preview.cell_count,
            resolution: preview.resolution,
          })}
        </li>
        <li>
          {t("zones.addressesInside", { count: preview.addresses.count })}
        </li>
        {preview.change && (
          <li>
            {t("zones.change", {
              added: preview.change.cells_added,
              removed: preview.change.cells_removed,
            })}{" "}
            {preview.change.addresses_lost > 0 && (
              <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-900">
                {t("zones.addressesLost", {
                  count: preview.change.addresses_lost,
                })}
              </span>
            )}
          </li>
        )}
      </ul>

      {preview.overlaps.length > 0 && (
        <div
          role="alert"
          className="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-amber-900"
        >
          <p className="font-medium">{t("zones.overlapTitle")}</p>
          <ul className="list-disc pl-5">
            {preview.overlaps.map((o) => (
              <li key={o.id}>
                {t("zones.overlapLine", {
                  name: o.name,
                  count: o.shared_cells,
                })}
              </li>
            ))}
          </ul>
        </div>
      )}

      {preview.points.length > 0 && (
        <div className="mt-3">
          <p className="font-medium">{t("zones.testResults")}</p>
          <ul>
            {preview.points.map((p, i) => (
              <li key={i}>
                {p.lat.toFixed(5)}, {p.lng.toFixed(5)}:{" "}
                {p.inside ? t("zones.served") : t("zones.notServed")}
              </li>
            ))}
          </ul>
        </div>
      )}

      {preview.addresses.by_commune.length > 0 && (
        <div className="mt-3">
          <p className="font-medium">{t("zones.byCommune")}</p>
          <p className="text-black/70">
            {preview.addresses.by_commune
              .map((c) => `${c.commune || t("zones.noCommune")} (${c.count})`)
              .join(", ")}
          </p>
        </div>
      )}

      <div className="mt-3">
        <p className="font-medium">
          {t("zones.branchesInside", { count: preview.branches.length })}
        </p>
        {preview.branches.length > 0 && (
          <ul className="text-black/70">
            {preview.branches.map((b) => (
              <li key={b.id}>
                {b.restaurant ? `${b.restaurant} - ` : ""}
                {b.name}
                {b.zone_name
                  ? ` (${t("zones.usesZone", { name: b.zone_name })})`
                  : ` (${t("zones.noZone")})`}
              </li>
            ))}
          </ul>
        )}
      </div>
      <p className="mt-3 text-xs text-black/55">{t("zones.privacyNote")}</p>
    </section>
  );
}
