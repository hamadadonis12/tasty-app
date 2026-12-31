/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, it, mock } from "node:test";

import { click, render, settle, type Rendered } from "./support/dom.tsx";

/** "Change" beside the driver: the kitchen asks TastyLife for another driver. */
const asked: unknown[][] = [];
mock.module(new URL("../src/lib/actions.ts", import.meta.url).href, {
  namedExports: {
    askAnotherDriver: async (...args: unknown[]) => {
      asked.push(args);
      return { ok: true, message: null };
    },
  },
});

let ChangeDriver: typeof import("../src/components/change-driver.tsx").ChangeDriver;
let view: Rendered | null = null;

before(async () => {
  ({ ChangeDriver } = await import("../src/components/change-driver.tsx"));
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

it("asks TastyLife with a reason and says the team is on it", async () => {
  view = await render(<ChangeDriver orderId="o-1" />);
  await click(view.byText("Change", "button"));
  await settle();
  assert.ok(view.text().includes("Ask for another driver"));

  const select = view.container.querySelector("select") as HTMLSelectElement;
  assert.deepEqual([...select.options].map((o) => o.value), ["late", "unreachable", "wrong_way", "behaviour", "other"]);

  await click(view.byText("Ask TastyLife", "button"));
  await settle();
  assert.deepEqual(asked[0], ["o-1", "late", ""]);
  assert.ok(view.text().includes("TastyLife has been asked"));
});
