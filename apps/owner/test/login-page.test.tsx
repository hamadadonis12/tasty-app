/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { setSearchParams } from "./support/next.ts";
import { render, settle, submit, type, type Rendered } from "./support/dom.tsx";

/**
 * The sign-in page, both steps (audit OP-10, tracker OP-19). The server
 * actions are stood in for; test/session-actions.test.ts covers them.
 */
type State = { error: string | null; needsCode?: boolean };

const sent: { step: string; fields: Record<string, string> }[] = [];
let passwordAnswer: State = { error: null };
let codeAnswer: State = { error: null, needsCode: true };

function fieldsOf(data: FormData): Record<string, string> {
  return Object.fromEntries(Array.from(data.entries()).map(([k, v]) => [k, String(v)]));
}

mock.module(new URL("../src/lib/session.ts", import.meta.url).href, {
  namedExports: {
    signIn: async (_state: State, data: FormData) => {
      sent.push({ step: "password", fields: fieldsOf(data) });
      return passwordAnswer;
    },
    answerTwoFactor: async (_state: State, data: FormData) => {
      sent.push({ step: "code", fields: fieldsOf(data) });
      return codeAnswer;
    },
  },
});

let LoginPage: typeof import("../src/app/login/page.tsx").default;

before(async () => {
  LoginPage = (await import("../src/app/login/page.tsx")).default;
});

let view: Rendered | null = null;

beforeEach(() => {
  sent.length = 0;
  passwordAnswer = { error: null };
  codeAnswer = { error: null, needsCode: true };
  setSearchParams("");
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

async function signInWith(email: string, password: string): Promise<void> {
  await type(view!.get("#identifier"), email);
  await type(view!.get("#password"), password);
  await submit(view!.get("form"));
  await settle();
}

describe("the sign-in page", () => {
  it("asks for an email and a password", async () => {
    view = await render(<LoginPage />);

    assert.equal(view.get("#identifier").getAttribute("autocomplete"), "username");
    assert.equal(view.get("#password").getAttribute("type"), "password");
    assert.equal(view.container.querySelector("#code"), null);
  });

  it("shows the API's sentence for a wrong password", async () => {
    passwordAnswer = { error: "Those details do not match our records." };
    view = await render(<LoginPage />);

    await signInWith("didier@example.cd", "nope");

    assert.deepEqual(sent, [{ step: "password", fields: { identifier: "didier@example.cd", password: "nope" } }]);
    assert.match(view.text(), /Those details do not match our records\./);
  });

  it("keeps the email after a wrong password, so only the password is typed again (report item 18)", async () => {
    passwordAnswer = { error: "Those details do not match our records." };
    view = await render(<LoginPage />);

    await signInWith("didier@example.cd", "nope");

    assert.equal((view.get("#identifier") as HTMLInputElement).value, "didier@example.cd");
  });

  it("asks for the code when two-step sign-in is on, and sends only the code", async () => {
    passwordAnswer = { error: null, needsCode: true };
    view = await render(<LoginPage />);

    await signInWith("didier@example.cd", "pw");

    const code = view.get("#code");
    assert.equal(code.getAttribute("autocomplete"), "one-time-code");
    assert.equal(view.container.querySelector("#password"), null, "the password is not asked for twice");

    await type(code, "123456");
    await submit(view.get("form"));
    await settle();

    assert.deepEqual(sent[1], { step: "code", fields: { code: "123456" } });
  });

  it("shows a wrong code's message and stays on the code step", async () => {
    passwordAnswer = { error: null, needsCode: true };
    codeAnswer = { error: "That code is not correct.", needsCode: true };
    view = await render(<LoginPage />);

    await signInWith("didier@example.cd", "pw");
    await type(view.get("#code"), "000000");
    await submit(view.get("form"));
    await settle();

    assert.match(view.text(), /That code is not correct\./);
    assert.ok(view.get("#code"));
  });

  it("says why the person is back on this page", async () => {
    setSearchParams("expired=1");
    view = await render(<LoginPage />);
    assert.match(view.text(), /expired|again/i);
  });
});
