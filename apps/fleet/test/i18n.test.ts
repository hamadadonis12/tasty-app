import assert from "node:assert/strict";
import { test } from "node:test";

import { en, fr, ln, lua, pickLocale, sw, translator } from "../src/lib/i18n/messages.ts";

test("every sentence exists in French, with the same placeholders", () => {
  for (const key of Object.keys(en) as (keyof typeof en)[]) {
    assert.ok(fr[key], `missing French for ${key}`);
    const want = (en[key].match(/\{\w+\}/g) ?? []).sort();
    const got = (fr[key].match(/\{\w+\}/g) ?? []).sort();
    assert.deepEqual(got, want, `placeholders differ for ${key}`);
  }
});

test("values are filled in", () => {
  assert.equal(translator("en")("live.idleFor", { count: 14 }), "Idle for 14 min");
  assert.equal(translator("fr")("live.idleFor", { count: 14 }), "Inactif depuis 14 min");
});

test("French unless the reader chose or reads English", () => {
  assert.equal(pickLocale(undefined, "fr-CD,fr;q=0.9"), "fr");
  assert.equal(pickLocale(undefined, "en-GB,en;q=0.8"), "en");
  assert.equal(pickLocale("en", "fr"), "en");
  assert.equal(pickLocale(undefined, null), "fr");
});

test("Lingala, Swahili and Tshiluba have every sentence, with the same placeholders", () => {
  for (const [name, dict] of [["Lingala", ln], ["Swahili", sw], ["Tshiluba", lua]] as const) {
    for (const key of Object.keys(en) as (keyof typeof en)[]) {
      assert.ok(dict[key]?.trim(), `missing ${name} for ${key}`);
      assert.deepEqual((dict[key].match(/\{\w+\}/g) ?? []).sort(), (en[key].match(/\{\w+\}/g) ?? []).sort(), `placeholders differ for ${key}`);
    }
  }
});

test("a Congolese language the browser or the reader asks for is used", () => {
  assert.equal(pickLocale(undefined, "ln-CD"), "ln");
  assert.equal(pickLocale(undefined, "sw"), "sw");
  assert.equal(pickLocale("lua", "fr"), "lua");
  assert.equal(pickLocale("xx", "pt"), "fr");
});
