/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, describe, it } from "node:test";

import { useState } from "react";

import { click, render, type Rendered } from "./support/dom.tsx";

/**
 * The id a form sends as `form_id` for duplicate protection (tracker G-129).
 * It must still be there after the form draws itself again - as it does the
 * moment it shows "working" - or a retry is sent with a new key and acted on
 * twice.
 */
let FormIdInput: typeof import("../src/components/form-id-input.tsx").FormIdInput;

before(async () => {
  FormIdInput = (await import("../src/components/form-id-input.tsx")).FormIdInput;
});

let view: Rendered | null = null;
afterEach(async () => {
  await view?.unmount();
  view = null;
});

function Form() {
  const [drawn, drawAgain] = useState(0);
  return (
    <form>
      <FormIdInput />
      <button type="button" onClick={() => drawAgain(drawn + 1)}>
        drawn {drawn}
      </button>
    </form>
  );
}

const sent = (form: HTMLElement): string => String(new FormData(form as HTMLFormElement).get("form_id") ?? "");

describe("a form's own id", () => {
  it("is set once the form is on the page, and survives the form drawing itself again", async () => {
    view = await render(<Form />);
    const form = view.get("form");
    const first = sent(form);
    assert.match(first, /^[0-9a-f-]{36}$/);

    await click(view.byText("drawn 0", "button"));
    await click(view.byText("drawn 1", "button"));

    assert.equal(view.byText("drawn 2", "button").tagName, "BUTTON");
    assert.equal(sent(form), first);
  });

  it("is new for each form", async () => {
    view = await render(
      <>
        <Form />
        <Form />
      </>,
    );
    const [one, two] = Array.from(view.container.querySelectorAll("form"));
    assert.notEqual(sent(one), sent(two));
  });
});

describe("random ids on plain HTTP", () => {
  it("still make an id when crypto.randomUUID is missing (not HTTPS)", async () => {
    const { randomId } = await import("../src/lib/random-id.ts");
    const original = globalThis.crypto.randomUUID;
    Object.defineProperty(globalThis.crypto, "randomUUID", { value: undefined, configurable: true });
    try {
      const a = randomId();
      const b = randomId();
      assert.match(a, /^[a-z0-9]+-[a-z0-9]+$/);
      assert.notEqual(a, b);
    } finally {
      Object.defineProperty(globalThis.crypto, "randomUUID", { value: original, configurable: true });
    }
  });
});
