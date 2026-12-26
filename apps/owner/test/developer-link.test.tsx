/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, it } from "node:test";

import { click, render, settle, type Rendered } from "./support/dom.tsx";
import { DeveloperLink } from "../src/components/developer-link.tsx";

/** "Copy developer link" on Integrations, for a restaurant with no till connected yet. */
let view: Rendered | null = null;

afterEach(async () => {
  await view?.unmount();
  view = null;
});

it("copies the public guide's address and says so", async () => {
  const written: string[] = [];
  Object.defineProperty(globalThis.navigator, "clipboard", { configurable: true, value: { writeText: async (text: string) => void written.push(text) } });

  view = await render(<DeveloperLink />);
  const button = view.byText("Copy developer link");
  await click(button);
  await settle();

  assert.equal(written.length, 1);
  assert.match(written[0], /\/developers\/pos$/);
  assert.ok(view.text().includes("Link copied"));
  assert.equal(view.container.querySelector("a")?.getAttribute("href"), "/developers/pos");
});
