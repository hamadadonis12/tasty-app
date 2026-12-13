/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import "./support/next.ts";
import { render, settle, submit, type, type Rendered } from "./support/dom.tsx";

/**
 * The public "Apply to join" form (staging report, item 14): every problem
 * is shown at once, each beside its own box.
 */
type Result = { ok: boolean; message: string | null; fields?: Record<string, string[]> };

const sent: unknown[] = [];
let answer: Result = { ok: true, message: null };

mock.module(new URL("../src/lib/actions.ts", import.meta.url).href, {
  namedExports: {
    applyToJoin: async (form: unknown) => {
      sent.push(form);
      return answer;
    },
  },
});

let ApplyPage: typeof import("../src/app/apply/page.tsx").default;

before(async () => {
  ApplyPage = (await import("../src/app/apply/page.tsx")).default;
});

let view: Rendered | null = null;

beforeEach(() => {
  sent.length = 0;
  answer = { ok: true, message: null };
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

async function fill(values: Record<string, string>): Promise<void> {
  for (const [id, value] of Object.entries(values)) await type(view!.get(`#${id}`), value);
}

const good = {
  restaurant_name: "Chez Didier",
  contact_name: "Didier",
  email: "didier@example.cd",
  phone: "+243 81 000 0000",
  address: "12 avenue du Commerce",
};

describe("apply to join", () => {
  it("shows a bad email and a bad phone together, each beside its box", async () => {
    view = await render(<ApplyPage />);
    await fill({ ...good, email: "not-an-email", phone: "abc" });
    await submit(view.get("form"));
    await settle();

    assert.equal(sent.length, 0, "nothing is sent while the form can see a problem");
    assert.match(view.get("#email-error").textContent ?? "", /name@example\.com/);
    assert.match(view.get("#phone-error").textContent ?? "", /phone number/);
    assert.equal(view.get("#email").getAttribute("aria-describedby"), "email-error");
    assert.equal(view.get("#phone").getAttribute("aria-invalid"), "true");
    assert.match(view.text(), /correct the 2 boxes/);
  });

  it("names every empty required box at once", async () => {
    view = await render(<ApplyPage />);
    await submit(view.get("form"));
    await settle();

    for (const id of ["restaurant_name", "contact_name", "email", "phone", "address"]) {
      assert.match(view.get(`#${id}-error`).textContent ?? "", /Fill in this box/, id);
    }
    assert.equal(view.container.querySelector("#cuisine-error"), null, "cuisine is optional");
  });

  it("spreads the server's refusal over the boxes too, keeping what was typed", async () => {
    answer = {
      ok: false,
      message: "The email field must be a valid email address.",
      fields: { email: ["The email field must be a valid email address."], phone: ["The phone field format is invalid."] },
    };
    view = await render(<ApplyPage />);
    await fill(good);
    await submit(view.get("form"));
    await settle();

    assert.equal(sent.length, 1);
    assert.match(view.get("#email-error").textContent ?? "", /valid email/);
    assert.match(view.get("#phone-error").textContent ?? "", /format is invalid/);
    assert.equal((view.get("#restaurant_name") as HTMLInputElement).value, "Chez Didier");
    assert.equal(view.container.querySelector('[role="alert"].rounded-xl'), null, "not repeated in a panel");
  });
});
