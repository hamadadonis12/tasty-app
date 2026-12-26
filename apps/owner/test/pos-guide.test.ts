import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import path from "node:path";
import { test } from "node:test";

import { guideHtml } from "../src/lib/pos-guide";

/*
 * The public POS guide (/developers/pos) is a copy kept beside the portal,
 * because the portal image is built without the docs folder. These checks
 * keep the copies the same as docs/integrations, and the links working.
 */
const here = path.resolve(import.meta.dirname, "..");
const docs = path.resolve(here, "../../docs/integrations");
const read = (file: string) => readFileSync(file, "utf8");

test("the guide and its files are the same as docs/integrations", () => {
  assert.equal(read(path.join(here, "content/pos-api.md")), read(path.join(docs, "pos-api.md")), "run: cp docs/integrations/pos-api.md apps/owner/content/");
  assert.equal(read(path.join(here, "public/developers/pos-openapi.json")), read(path.join(docs, "pos-openapi.json")));
  for (const name of ["TastyLife-POS-API.postman_collection.json", "TastyLife-POS-Sandbox.postman_environment.json"]) {
    assert.equal(read(path.join(here, "public/developers", name)), read(path.join(docs, "postman", name)));
  }
});

test("links point to files served beside the guide, and internal notes lose their link", () => {
  const html = guideHtml("See [the spec](pos-openapi.json), [Postman](postman/TastyLife-POS-API.postman_collection.json), [notes](pos-research.md) and [events](#events).");
  assert.match(html, /href="\/developers\/pos-openapi\.json"/);
  assert.match(html, /href="\/developers\/TastyLife-POS-API\.postman_collection\.json"/);
  assert.doesNotMatch(html, /pos-research\.md/);
  assert.match(html, /notes/);
  assert.match(html, /href="#events"/);
});

test("headings get ids that the guide's own contents list links to", () => {
  const html = guideHtml(read(path.join(here, "content/pos-api.md")));
  for (const anchor of ["quick-start-in-5-steps", "authentication", "go-live-checklist"]) {
    assert.match(html, new RegExp(`id="${anchor}"`), anchor);
  }
});
