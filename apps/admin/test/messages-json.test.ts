import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";

import { en, fr } from "../src/lib/i18n/messages.ts";

/**
 * The dictionaries are plain JSON files (tracker OP-20). These checks read the
 * files themselves, as a translator would hand them back, rather than through
 * the typed loader - so a file that is valid JSON but the wrong shape is
 * caught here, not on a page.
 */
const read = (lang: string): Record<string, unknown> =>
  JSON.parse(readFileSync(new URL(`../src/lib/i18n/${lang}.json`, import.meta.url), "utf8"));

const raw = { en: read("en"), fr: read("fr") };

describe("the message files", () => {
  it("are flat maps of key to sentence", () => {
    for (const [lang, dict] of Object.entries(raw)) {
      assert.equal(Array.isArray(dict), false, `${lang}.json is a list`);
      for (const [key, value] of Object.entries(dict)) {
        assert.equal(typeof value, "string", `${lang}.json: ${key} is not a sentence`);
        assert.notEqual((value as string).trim(), "", `${lang}.json: ${key} is empty`);
      }
    }
  });

  it("hold every key in both languages", () => {
    const missingInFrench = Object.keys(raw.en).filter((key) => !(key in raw.fr));
    const missingInEnglish = Object.keys(raw.fr).filter((key) => !(key in raw.en));

    assert.deepEqual(missingInFrench, [], "keys in en.json but not in fr.json");
    assert.deepEqual(missingInEnglish, [], "keys in fr.json but not in en.json");
  });

  it("are what the console loads", () => {
    assert.deepEqual({ ...en }, raw.en);
    assert.deepEqual({ ...fr }, raw.fr);
  });

  it("translate the sentences rather than copy the English", () => {
    // A few words are the same in both ("Restaurants", "Total"); a whole file copied
    // across is not a translation.
    const same = Object.keys(raw.en).filter((key) => raw.en[key] === raw.fr[key]);
    assert.ok(same.length < Object.keys(raw.en).length * 0.15, `${same.length} French sentences are the English ones`);
  });
});
