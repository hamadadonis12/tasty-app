import assert from "node:assert/strict";
import { test } from "node:test";

import { inChatLanguage, moreLanguages } from "../src/lib/more-languages";

const reply = { body_en: "Hello", body_fr: "Bonjour", body_ln: "Mbote", body_sw: "", body_lua: null };

test("a ready answer comes in the chat's own language", () => {
  assert.equal(inChatLanguage(reply, "body", "ln"), "Mbote");
  assert.equal(inChatLanguage(reply, "body", "en"), "Hello");
  assert.equal(inChatLanguage(reply, "body", "fr"), "Bonjour");
});

test("Swahili or Tshiluba not written yet falls back to French, never English", () => {
  assert.equal(inChatLanguage(reply, "body", "sw"), "Bonjour");
  assert.equal(inChatLanguage(reply, "body", "lua"), "Bonjour");
});

test("only the inputs a form has are sent", () => {
  const form = new FormData();
  form.set("body_ln", " Mbote ");
  form.set("body_sw", "");
  assert.deepEqual(moreLanguages(form, ["body"]), { body_ln: "Mbote", body_sw: "" });
});
