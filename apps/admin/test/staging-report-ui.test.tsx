/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, describe, it, mock } from "node:test";

import { click, render, settle, submit, type, type Rendered } from "./support/dom.tsx";
import { ActionForm } from "../src/components/action-form.tsx";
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

describe("a form keeps what was typed when the server refuses it (R4)", () => {
  it("keeps the values after a refusal and clears them after it worked", async () => {
    const answers = [
      { ok: false, message: "The percentage cannot be more than 100%." },
      { ok: true, message: "Code made." },
    ];
    const seen: string[] = [];
    const action = async (_state: unknown, form: FormData) => {
      seen.push(String(form.get("code")));
      return answers.shift()!;
    };

    view = await render(
      <ActionForm action={action} submitLabel="Make code">
        <input name="code" defaultValue="" />
        <input name="percent" defaultValue="" />
      </ActionForm>,
    );

    const code = view.get('input[name="code"]') as HTMLInputElement;
    const percent = view.get('input[name="percent"]') as HTMLInputElement;
    await type(code, "QACLAUDE150");
    await type(percent, "150");
    await submit(view.get("form"));
    await settle();

    assert.match(view.text(), /cannot be more than 100%/);
    assert.equal(code.value, "QACLAUDE150");
    assert.equal(percent.value, "150");

    await type(percent, "10");
    await submit(view.get("form"));
    await settle();

    assert.deepEqual(seen, ["QACLAUDE150", "QACLAUDE150"]);
    assert.match(view.text(), /Code made/);
    assert.equal(code.value, "");
  });
});
