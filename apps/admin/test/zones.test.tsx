/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** The zone drawing tool (enterprise gaps A4). The map itself needs a browser; its helpers and actions do not. */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let ZonesPage: Page<Record<string, never>>;
let actions: typeof import("../src/lib/zones-actions.ts");
let geo: typeof import("../src/lib/zones-geo.ts");

before(async () => {
  ZonesPage = (await import("../src/app/(console)/zones/page.tsx")).default as unknown as Page<Record<string, never>>;
  actions = await import("../src/lib/zones-actions.ts");
  geo = await import("../src/lib/zones-geo.ts");
});

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_admin_session", { value: "tok-1" });
  cookieJar.set("tastylife_lang", { value: "en" });
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const CITY = "11111111-1111-4111-8111-111111111111";
const ZONE = "22222222-2222-4222-8222-222222222222";
const VERSION = "33333333-3333-4333-8333-333333333333";

const square: [number, number][] = [
  [-4.34, 15.28],
  [-4.34, 15.32],
  [-4.3, 15.32],
  [-4.3, 15.28],
];

describe("zone shapes in the browser", () => {
  it("writes GeoJSON as closed [lng, lat] rings and reads it back", () => {
    const geometry = geo.toGeoJson(square);
    assert.equal(geometry.type, "Polygon");
    assert.deepEqual(geometry.coordinates[0][0], [15.28, -4.34]);
    assert.deepEqual(geometry.coordinates[0][4], geometry.coordinates[0][0]);
    assert.deepEqual(geo.fromGeoJson(geometry).outline, square);
  });

  it("reads an imported file: a feature with a name, and refuses what is not one polygon", () => {
    const feature = { type: "Feature", properties: { name: "Gombe" }, geometry: geo.toGeoJson(square) };
    const read = geo.readGeoJson(JSON.stringify({ type: "FeatureCollection", features: [feature] }));
    assert.ok(read.ok);
    assert.equal(read.ok && read.name, "Gombe");

    assert.deepEqual(geo.readGeoJson("not json"), { ok: false, problem: "notJson" });
    assert.deepEqual(geo.readGeoJson(JSON.stringify({ type: "FeatureCollection", features: [feature, feature] })), { ok: false, problem: "severalShapes" });
    assert.deepEqual(geo.readGeoJson(JSON.stringify({ type: "MultiPolygon", coordinates: [] })), { ok: false, problem: "multiPart" });
    assert.deepEqual(geo.readGeoJson(JSON.stringify({ type: "Point", coordinates: [1, 2] })), { ok: false, problem: "notPolygon" });
  });

  it("notices an outline that crosses itself, offers middle points and reads typed points", () => {
    assert.equal(geo.crossesItself(square), false);
    assert.equal(geo.crossesItself([square[0], square[2], square[1], square[3]]), true);
    assert.deepEqual(geo.midpoints(square)[0], { after: 0, at: [-4.34, 15.3] });
    assert.deepEqual(geo.parsePoint(" -4.3167, 15.3 "), [-4.3167, 15.3]);
    assert.equal(geo.parsePoint("95, 10"), null);
    assert.equal(geo.parsePoint("Gombe"), null);
  });
});

describe("zones page and actions", () => {
  it("lists zones by city with their state and version", async () => {
    apiAnswers(() => ({
      body: {
        data: {
          zones: [
            { id: ZONE, name: "Gombe", active: true, city: { id: CITY, name: "Kinshasa" }, cell_count: 24, branch_count: 2, version_in_use: 1, latest_version: 2, drawn: true },
            { id: VERSION, name: "Old", active: false, city: { id: CITY, name: "Kinshasa" }, cell_count: 5, branch_count: 0, version_in_use: null, latest_version: null, drawn: false },
          ],
          cities: [{ id: CITY, name: "Kinshasa", active: true, centre: { lat: -4.3, lng: 15.3 } }],
        },
      },
    }));

    view = await render(await ZonesPage({}));
    const text = view.text();
    assert.match(text, /Delivery zones/);
    assert.match(text, /Gombe/);
    assert.match(text, /Version 1/);
    assert.match(text, /version 2 saved, not in use/);
    assert.match(text, /Not drawn/);
    assert.ok(view.container.querySelector(`a[href="/zones/new?city=${CITY}"]`));
  });

  it("previews without saving and shows the API's reason for refusing a shape", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Check the form.", { geometry: ["The outline crosses itself. Move the corners so that no two edges cross."] }));

    const result = await actions.previewZone({ geometry: geo.toGeoJson(square), cityId: CITY, points: [{ lat: -4.3, lng: 15.3 }] });
    assert.deepEqual(result, { ok: false, message: "The outline crosses itself. Move the corners so that no two edges cross." });
    assert.equal(apiCalls[0].method, "POST");
    assert.equal(apiCalls[0].path, "/admin/zones/preview");
    assert.deepEqual((apiCalls[0].body as { points: unknown[] }).points, [{ lat: -4.3, lng: 15.3 }]);
    assert.deepEqual(revalidated, []);
  });

  it("creates a zone once per click, needs a name, and puts a version in use", async () => {
    assert.equal((await actions.createZone({ name: " ", cityId: CITY, geometry: geo.toGeoJson(square) })).ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ status: 201, body: { data: { id: ZONE, latest_version: { version: 1 }, version_in_use: { version: 1 } } } }));
    const first = await actions.createZone({ name: "Gombe", cityId: CITY, geometry: geo.toGeoJson(square), clickId: "click-0001" });
    await actions.createZone({ name: "Gombe", cityId: CITY, geometry: geo.toGeoJson(square), clickId: "click-0001" });
    assert.ok(first.ok);
    const key = (i: number) => apiCalls[i].headers["Idempotency-Key"] ?? apiCalls[i].headers["idempotency-key"];
    assert.match(String(key(0)), /^[0-9a-f]{64}$/);
    assert.equal(key(0), key(1));
    assert.deepEqual(revalidated, ["/zones", "/zones"]);

    const activated = await actions.activateZoneVersion({ zoneId: ZONE, versionId: VERSION, reason: "Launch" });
    assert.ok(activated.ok);
    assert.equal(apiCalls[2].path, `/admin/zones/${ZONE}/versions/${VERSION}/activate`);
    assert.deepEqual(apiCalls[2].body, { reason: "Launch" });

    // A made-up id never reaches the API.
    assert.equal((await actions.setZoneBranches({ zoneId: "../admin", branchIds: [] })).ok, false);
    assert.equal(apiCalls.length, 3);
  });
});
