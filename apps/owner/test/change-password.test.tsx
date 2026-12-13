/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { render, settle, submit, type, type Rendered } from "./support/dom.tsx";

/** "Change password" on the Account page (staging report, S16). */
type Result = { ok: boolean; message: string | null; fields?: Record<string, string[]> };
const sent: unknown[][] = [];
let answer: Result = { ok: true, message: "Your password is changed. 1 other device was signed out." };

mock.module(new URL("../src/lib/password.ts", import.meta.url).href, {
  namedExports: {
    changePassword: async (...args: unknown[]) => {
      sent.push(args);
      return answer;
    },
  },
});

let form: typeof import("../src/components/change-password-form.tsx");

before(async () => {
  form = await import("../src/components/change-password-form.tsx");
});

let view: Rendered | null = null;

beforeEach(() => {
  sent.length = 0;
  answer = { ok: true, message: "Your password is changed. 1 other device was signed out." };
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

async function fill(current: string, password: string, again: string): Promise<void> {
  await type(view!.get("#change-current_password"), current);
  await type(view!.get("#change-password"), password);
  await type(view!.get("#change-password_confirmation"), again);
  await submit(view!.get("form"));
  await settle();
}

describe("changing the password", () => {
  it("checks the boxes first and says each problem beside its box", async () => {
    view = await render(<form.ChangePasswordForm />);
    await fill("", "short", "short");
    assert.match(view.get("#change-current_password-error").textContent ?? "", /current password/);
    assert.match(view.get("#change-password-error").textContent ?? "", /at least 12/);

    await fill("old-one", "kitchen-open-2026", "kitchen-open-2027");
    assert.match(view.get("#change-password_confirmation-error").textContent ?? "", /do not match/);
    assert.equal(sent.length, 0);
  });

  it("sends it, says other devices were signed out, and empties the boxes", async () => {
    view = await render(<form.ChangePasswordForm />);
    await fill("old-one", "kitchen-open-2026", "kitchen-open-2026");

    assert.deepEqual(sent, [["old-one", "kitchen-open-2026", "kitchen-open-2026"]]);
    assert.match(view.text(), /1 other device was signed out/);
    assert.equal((view.get("#change-password") as HTMLInputElement).value, "");
  });

  it("puts a wrong current password beside its box", async () => {
    answer = { ok: false, message: "That is not your current password.", fields: { current_password: ["That is not your current password."] } };
    view = await render(<form.ChangePasswordForm />);
    await fill("wrong", "kitchen-open-2026", "kitchen-open-2026");

    assert.match(view.get("#change-current_password-error").textContent ?? "", /not your current password/);
    assert.equal(view.container.querySelector('[role="alert"]'), null);
  });
});
