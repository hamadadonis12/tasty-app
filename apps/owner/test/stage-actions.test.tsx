/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { act } from "react";

import { click, render, settle, type, type Rendered } from "./support/dom.tsx";

/** Cancelling an order from the portal (staging report, P12). */
const calls: unknown[][] = [];

mock.module(new URL("../src/lib/actions.ts", import.meta.url).href, {
  namedExports: {
    advanceOrder: async (...args: unknown[]) => {
      calls.push(args);
      return { ok: true, message: null };
    },
  },
});

let stage: typeof import("../src/components/stage-actions.tsx");

before(async () => {
  stage = await import("../src/components/stage-actions.tsx");
});

let view: Rendered | null = null;

beforeEach(() => {
  calls.length = 0;
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

async function choose(select: HTMLSelectElement, value: string): Promise<void> {
  await act(async () => {
    select.value = value;
    select.dispatchEvent(new Event("change", { bubbles: true }));
  });
}

describe("cancelling with another reason", () => {
  it("asks which reason in a few words before cancelling, and sends it", async () => {
    view = await render(<stage.StageActions orderId="o-1" stages={["accepted", "cancelled"]} />);

    await click(view.byText("Cancel order", "button"));
    // Reasons are cards to tap (agreed design).
    await click(view.get('input[name="cancel-o-1"][value="other"]'));
    assert.match(view.text(), /Which reason\?/);

    await click(view.byText("Cancel the order", "button"));
    await settle();
    assert.equal(calls.length, 0, "not cancelled without the reason");
    assert.match(view.text(), /Say in a few words why/);

    await type(view.get("#cancel-note-o-1"), "Gas bottle ran out");
    await click(view.byText("Cancel the order", "button"));
    await settle();

    assert.equal(calls.length, 1);
    assert.deepEqual(calls[0].slice(0, 3), ["o-1", "cancelled", { code: "other", note: "Gas bottle ran out" }]);
  });

  it("keeps the note optional for a listed reason", async () => {
    view = await render(<stage.StageActions orderId="o-2" stages={["cancelled"]} />);

    await click(view.byText("Cancel order", "button"));
    await click(view.byText("Cancel the order", "button"));
    await settle();

    assert.deepEqual(calls[0].slice(0, 3), ["o-2", "cancelled", { code: "item_unavailable", note: undefined }]);
  });
});
