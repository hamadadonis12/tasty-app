/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, describe, it, mock } from "node:test";

import "./support/next.ts";
import { render, settle, type Rendered } from "./support/dom.tsx";

/**
 * Where invitation and reset e-mails land (tracker NF-162). The link's
 * one-time token must not stay in the address bar, nor leave with the
 * Referer of anything the page loads.
 */
mock.module(new URL("../src/lib/password.ts", import.meta.url).href, {
  namedExports: {
    setPassword: async () => ({ error: null, done: null }),
    requestReset: async () => ({ error: null, done: null }),
  },
});

let SetPasswordPage: typeof import("../src/app/set-password/page.tsx").default;
let headers: typeof import("../security-headers.ts");

before(async () => {
  SetPasswordPage = (await import("../src/app/set-password/page.tsx")).default;
  headers = await import("../security-headers.ts");
});

let view: Rendered | null = null;

afterEach(async () => {
  await view?.unmount();
  view = null;
  window.history.replaceState(null, "", "/");
});

async function open(query: Record<string, string>): Promise<Rendered> {
  window.history.replaceState(null, "", `/set-password?${new URLSearchParams(query)}`);
  const page = await render(<SetPasswordPage searchParams={Promise.resolve(query)} />);
  await settle();
  return page;
}

describe("the set-password page", () => {
  it("keeps the token in the form and takes it out of the address bar", async () => {
    view = await open({ token: "one-time-SECRET", email: "owner@example.cd", kind: "invite" });

    assert.equal(view.get('input[name="token"]').getAttribute("value"), "one-time-SECRET");
    assert.equal(window.location.pathname, "/set-password");
    assert.equal(window.location.search, "");
    assert.doesNotMatch(window.location.href, /SECRET/);
  });

  it("takes it out even when the link is incomplete", async () => {
    view = await open({ token: "one-time-SECRET" });

    assert.equal(view.container.querySelector('input[name="token"]'), null);
    assert.equal(window.location.search, "");
  });

  it("never sends the address on as a Referer, only the site", () => {
    for (const path of ["/set-password", "/", "/login"]) {
      assert.equal(headers.headersFor(path)["Referrer-Policy"], "strict-origin", path);
    }
  });
});
