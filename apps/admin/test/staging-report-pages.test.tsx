/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, requestHeaders, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Staging report fixes on the console's pages and downloads. */
let exportRoute: typeof import("../src/app/exports/[kind]/route.ts");
let EmailsPage: typeof import("../src/app/(console)/emails/page.tsx").default;

before(async () => {
  exportRoute = await import("../src/app/exports/[kind]/route.ts");
  EmailsPage = (await import("../src/app/(console)/emails/page.tsx")).default;
});

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  requestHeaders.clear();
  cookieJar.set("tastylife_admin_session", { value: "tok-1" });
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

describe("downloads follow the console's language (S18)", () => {
  it("asks for English headings when the browser is English and no language was picked", async () => {
    const { NextRequest } = await import("next/server");
    requestHeaders.set("accept-language", "en-GB,en;q=0.9");
    apiAnswers(() => ({ body: "Name\n" }));

    await exportRoute.GET(new NextRequest("http://localhost/exports/restaurants"), { params: Promise.resolve({ kind: "restaurants" }) });

    const sent = apiCalls[0].headers["Accept-Language"] ?? apiCalls[0].headers["accept-language"];
    assert.equal(sent, "en");
  });

  it("keeps a language the person picked", async () => {
    const { NextRequest } = await import("next/server");
    requestHeaders.set("accept-language", "en-GB,en;q=0.9");
    cookieJar.set("tastylife_lang", { value: "fr" });
    apiAnswers(() => ({ body: "Nom\n" }));

    await exportRoute.GET(new NextRequest("http://localhost/exports/restaurants"), { params: Promise.resolve({ kind: "restaurants" }) });

    assert.equal(apiCalls[0].headers["Accept-Language"] ?? apiCalls[0].headers["accept-language"], "fr");
  });
});

describe("Emails sent (finding 1)", () => {
  it("lists what went out and warns when the server has no mail service", async () => {
    cookieJar.set("tastylife_lang", { value: "en" });
    apiAnswers(() => ({
      body: {
        data: [
          { id: "e-1", to: "d•••@burgerlab.test", kind: "AccountInvitation", subject: "Your TastyLife account is ready", status: "not_delivered", mailer: "log", error: "No mail service is set up.", created_at: "2026-12-13T07:35:00Z" },
        ],
        meta: { page: 1, per_page: 50, total: 1, mail: { mailer: "log", delivers: false, warning: "No mail service is set up on this server." } },
      },
    }));

    view = await render(await EmailsPage({ searchParams: Promise.resolve({}) }));
    const text = view.text();

    assert.match(text, /Emails are not reaching anyone/);
    assert.match(text, /d•••@burgerlab\.test/);
    assert.match(text, /Invitation to set a password/);
    assert.match(text, /Not delivered \(no mail service\)/);
    assert.equal(apiCalls[0].path, "/admin/emails?page=1");
  });
});
