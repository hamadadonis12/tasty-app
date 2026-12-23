import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { money, shortDateTime, shortTime } from "../src/lib/format.ts";
import { en, fr, ln, lua, sw } from "../src/lib/i18n/messages.ts";
import { pickLocale, translate } from "../src/lib/i18n/translate.ts";

/**
 * Rows 53 and 54 of the gap review: the admin console in French and English, and
 * every time on Kinshasa's clock.
 */
describe("the French dictionary", () => {
  it("has every key the English one has", () => {
    assert.deepEqual(Object.keys(fr).sort(), Object.keys(en).sort());
  });

  it("keeps every placeholder and plural form", () => {
    for (const key of Object.keys(en) as (keyof typeof en)[]) {
      const wanted = (en[key].match(/\{\w+\}/g) ?? []).sort();
      const got = (fr[key].match(/\{\w+\}/g) ?? []).sort();

      assert.deepEqual([...new Set(got)], [...new Set(wanted)], `placeholders differ for ${key}`);
      assert.equal(fr[key].split("|").length, en[key].split("|").length, `plural forms differ for ${key}`);
    }
  });
});

describe("translating", () => {
  it("fills placeholders", () => {
    assert.equal(translate("fr", "manual.dispatchReference", { reference: "TL-1" }), "Attribuer TL-1");
    assert.equal(translate("en", "manual.dispatchReference", { reference: "TL-1" }), "Dispatch TL-1");
  });

  it("uses each language's own plural rule", () => {
    // French counts zero as singular; English does not.
    assert.equal(translate("fr", "manual.entries", { count: 0 }), "0 écriture");
    assert.equal(translate("en", "manual.entries", { count: 0 }), "0 entries");
    assert.equal(translate("en", "action.dispatched", { reference: "TL-1", count: 1 }), "TL-1 offered to 1 driver.");
    assert.equal(translate("en", "action.dispatched", { reference: "TL-1", count: 3 }), "TL-1 offered to 3 drivers.");
  });
});

describe("choosing the language", () => {
  it("prefers the stored choice", () => {
    assert.equal(pickLocale("en", "fr-FR,fr"), "en");
  });

  it("follows the browser when nothing is stored", () => {
    assert.equal(pickLocale(undefined, "en-GB,en;q=0.9"), "en");
    assert.equal(pickLocale(undefined, "fr-CD,fr;q=0.9"), "fr");
  });

  it("follows a Congolese language the browser asks for", () => {
    assert.equal(pickLocale(undefined, "ln-CD"), "ln");
    assert.equal(pickLocale(undefined, "sw-CD,fr;q=0.8"), "sw");
    assert.equal(pickLocale("lua", "fr-FR"), "lua");
  });

  it("is French when the browser asks for something else", () => {
    assert.equal(pickLocale(undefined, "pt-AO"), "fr");
    assert.equal(pickLocale(undefined, null), "fr");
  });
});

describe("times are Kinshasa's", () => {
  // 10:40 UTC is 11:40 in Kinshasa, whatever zone this test runs in. The
  // portal used to print the server's own zone: 13:40 on a machine in Beirut.
  const at = "2026-10-03T10:40:00Z";

  it("shows a time on Kinshasa's clock", () => {
    // Labelled with the city (staging report, finding 10).
    assert.equal(shortTime(at, "fr"), "11:40 Kinshasa");
    assert.equal(shortTime(at, "en"), "11:40 Kinshasa");
  });

  it("puts the date on Kinshasa's calendar near midnight", () => {
    // 23:30 UTC on the 3rd is already the 4th in Kinshasa.
    assert.match(shortDateTime("2026-10-03T23:30:00Z", "en"), /^04 Oct 00:30 Kinshasa$/);
  });
});

describe("money", () => {
  it("shows the currency the order is in", () => {
    assert.equal(money(1_400_000), "14 000 FC");
    // Cents kept for dollars (audit NF-138).
    assert.equal(money(1_250, "USD"), "$12.50");
    assert.equal(money(1_299, "USD"), "$12.99");
  });
});

describe("the browser's language list (G-53)", () => {
  it("uses the first language we have, not only the first listed", () => {
    assert.equal(pickLocale(undefined, "pt, en;q=0.8"), "en");
    assert.equal(pickLocale(undefined, "ln, en;q=0.8"), "ln");
    assert.equal(pickLocale(undefined, "de, fr;q=0.5, en;q=0.4"), "fr");
    assert.equal(pickLocale(undefined, "en;q=0.2, fr;q=0.9"), "fr");
    assert.equal(pickLocale(undefined, null), "fr");
  });
});

describe("Lingala, Swahili and Tshiluba", () => {
  for (const [name, dict] of [["Lingala", ln], ["Swahili", sw], ["Tshiluba", lua]] as const) {
    it(`${name} has every key, placeholder and plural form`, () => {
      assert.deepEqual(Object.keys(dict).sort(), Object.keys(en).sort());
      for (const key of Object.keys(en) as (keyof typeof en)[]) {
        assert.ok(dict[key].trim() !== "", `empty ${name} for ${key}`);
        assert.deepEqual([...new Set((dict[key].match(/\{\w+\}/g) ?? []).sort())], [...new Set((en[key].match(/\{\w+\}/g) ?? []).sort())], `placeholders differ for ${key}`);
        assert.equal(dict[key].split("|").length, en[key].split("|").length, `plural forms differ for ${key}`);
      }
    });
  }
});
