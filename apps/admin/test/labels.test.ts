import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { codeLabel, humanise } from "../src/lib/labels.ts";
import { translatorFor } from "../src/lib/i18n/translate.ts";

describe("words for codes (AP-10)", () => {
  it("uses the translation when there is one", () => {
    assert.equal(codeLabel(translatorFor("fr"), "kyc", "approved"), "Approuvé");
    assert.equal(codeLabel(translatorFor("en"), "stage", "toCustomer"), "On the way");
  });

  it("makes an unknown code readable instead of raw", () => {
    assert.equal(humanise("delivery.handover_unlocked"), "Delivery · handover unlocked");
    assert.equal(codeLabel(translatorFor("en"), "audit", "some.new_action"), "Some · new action");
    assert.equal(codeLabel(translatorFor("en"), "kyc", null), "—");
  });
});
