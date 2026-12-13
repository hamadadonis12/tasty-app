import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { before, describe, it } from "node:test";

import { GlobalRegistrator } from "@happy-dom/global-registrator";

/**
 * Names on the console's maps are shown as words, never run as markup
 * (security review, December 2026). A customer's neighbourhood, a driver's
 * name and a restaurant's or branch's name are typed by those people, and
 * Leaflet puts a tooltip given as a string into the page as HTML.
 */
if (!("document" in globalThis)) GlobalRegistrator.register({ url: "http://localhost/" });

type Leaflet = typeof import("leaflet");
let L: Leaflet;
let mapText: typeof import("../src/lib/map-text.ts").mapText;

before(async () => {
  const loaded = (await import("leaflet")) as unknown as { default?: Leaflet } & Leaflet;
  L = loaded.default ?? loaded;
  ({ mapText } = await import("../src/lib/map-text.ts"));
});

// Markup that fetches nothing, so the test needs no network.
const ATTACK = '<b id="planted" onmouseover="alert(document.cookie)">Gombe</b>';

/**
 * The tooltip's content drawn as Leaflet draws it when the tooltip opens.
 * No whole map: happy-dom gives a map no size, and Leaflet then works
 * without end.
 */
function openTooltip(content: string | HTMLElement): HTMLElement {
  const tooltip = L.tooltip().setContent(content) as unknown as {
    _initLayout(): void;
    _updateContent(): void;
    _contentNode: HTMLElement;
  };
  tooltip._initLayout();
  tooltip._updateContent();
  return tooltip._contentNode;
}

describe("map tooltips", () => {
  it("a string tooltip is markup in Leaflet: the reason for mapText", () => {
    const tooltip = openTooltip(ATTACK);
    assert.equal(tooltip.querySelector("#planted") !== null, true, "Leaflet reads a string as HTML");
  });

  it("a name given through mapText stays plain words", () => {
    const tooltip = openTooltip(mapText(`TL-1042 · ${ATTACK}`));

    // Booleans, not elements: node:assert describing a happy-dom element
    // runs out of memory.
    assert.equal(tooltip.querySelector("#planted") !== null, false);
    assert.equal(tooltip.querySelectorAll("*").length, 1, "only the span mapText made");
    assert.equal(tooltip.textContent, `TL-1042 · ${ATTACK}`);
  });

  it("every tooltip on the console's maps goes through mapText", () => {
    for (const file of ["src/components/live-map-view.tsx", "src/app/(console)/zones/zone-map.tsx"]) {
      const source = readFileSync(new URL(`../${file}`, import.meta.url), "utf8");
      const calls = source.match(/\.bind(Tooltip|Popup)\(/g) ?? [];
      const safe = source.match(/\.bind(Tooltip|Popup)\(mapText\(/g) ?? [];

      assert.ok(calls.length > 0, `${file} draws tooltips`);
      assert.equal(safe.length, calls.length, `${file}: every tooltip passes its words through mapText`);
      assert.doesNotMatch(source, /\.set(Tooltip|Popup)?Content\(/, `${file}: no tooltip content set as a string`);
    }
  });
});
