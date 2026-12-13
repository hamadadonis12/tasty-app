/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, describe, it } from "node:test";

import { render, settle, submit, type, type Rendered } from "./support/dom.tsx";
import { ActionForm } from "../src/components/action-form.tsx";

/** A form posted to a server action (staging report, S11). */
let view: Rendered | null = null;

afterEach(async () => {
  await view?.unmount();
  view = null;
});

describe("ActionForm", () => {
  it("keeps what was typed when the action refuses, and empties once it is saved", async () => {
    let ok = false;
    const action = async () => (ok ? { ok: true, message: "Saved." } : { ok: false, message: "That code is already used." });
    view = await render(
      <ActionForm action={action} submitLabel="Save">
        <input name="code" />
      </ActionForm>,
    );
    const box = view.get('input[name="code"]') as HTMLInputElement;

    await type(box, "SUMMER");
    await submit(view.get("form"));
    await settle();
    assert.match(view.text(), /already used/);
    assert.equal(box.value, "SUMMER");

    ok = true;
    await submit(view.get("form"));
    await settle();
    assert.match(view.text(), /Saved\./);
    assert.equal(box.value, "");
  });
});
