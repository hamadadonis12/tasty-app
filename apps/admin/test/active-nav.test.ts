import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { activeHref } from "../src/lib/active-nav.ts";

describe("which menu entry is lit", () => {
  const hrefs = ["/", "/drivers", "/drivers/documents", "/orders"];

  it("picks the most specific page", () => {
    assert.equal(activeHref("/drivers/documents", hrefs), "/drivers/documents");
    assert.equal(activeHref("/drivers/42", hrefs), "/drivers");
    assert.equal(activeHref("/orders/abc", hrefs), "/orders");
  });

  it("lights the overview only on the overview", () => {
    assert.equal(activeHref("/", hrefs), "/");
    assert.equal(activeHref("/security", hrefs), null);
  });
});
