import assert from "node:assert/strict";
import { test } from "node:test";

import { toKinshasaInput } from "../src/lib/kinshasa-time.ts";

test("an instant shows as Kinshasa local time in the edit form (AP-13, G-164)", () => {
  assert.equal(toKinshasaInput("2026-12-02T23:30:00Z"), "2026-12-03T00:30");
  assert.equal(toKinshasaInput(null), "");
  assert.equal(toKinshasaInput("not a date"), "");
});
