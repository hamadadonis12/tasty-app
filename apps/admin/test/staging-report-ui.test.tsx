/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, describe, it, mock } from "node:test";

import { click, render, type Rendered } from "./support/dom.tsx";
import { ConfirmSubmit } from "../src/components/confirm-submit.tsx";

/** Staging report fixes in the console's components. */
let view: Rendered | null = null;

afterEach(async () => {
  mock.timers.reset();
  await view?.unmount();
  view = null;
});

describe("the “Yes, approve” question stays until it is answered (finding 15)", () => {
  it("is still there long after the first click, and “Keep as is” closes it", async () => {
    mock.timers.enable({ apis: ["setTimeout"] });
    view = await render(
      <form>
        <ConfirmSubmit label="Approve" pendingLabel="Working…" pending={false} className="btn" />
      </form>,
    );

    await click(view.byText("Approve", "button"));
    mock.timers.tick(60_000);
    const { act } = await import("react");
    await act(async () => {});

    assert.ok(view.byText("Yes, Approve", "button"));

    await click(view.byText("Keep as is", "button"));
    assert.doesNotMatch(view.text(), /Yes/);
  });
});
