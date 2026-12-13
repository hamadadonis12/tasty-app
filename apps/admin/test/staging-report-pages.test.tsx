/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, requestHeaders, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Staging report fixes on the console's pages and downloads. */
let exportRoute: typeof import("../src/app/exports/[kind]/route.ts");
let EmailsPage: typeof import("../src/app/(console)/emails/page.tsx").default;
let decisions: typeof import("../src/lib/decision-actions.ts");

before(async () => {
  exportRoute = await import("../src/app/exports/[kind]/route.ts");
  EmailsPage = (await import("../src/app/(console)/emails/page.tsx")).default;
  decisions = await import("../src/lib/decision-actions.ts");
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

describe("delivery fees (S22)", () => {
  it("refuses a negative fee with a message instead of saving 0", async () => {
    cookieJar.set("tastylife_lang", { value: "en" });
    const form = new FormData();
    for (const [k, v] of Object.entries({ id: "", name: "QA neg fee", base_fee: "-500", per_ring: "0" })) form.set(k, v);

    const result = await decisions.saveFeeRule(null, form);

    assert.equal(result.ok, false);
    assert.match(result.message, /“-500” is not an amount/);
    assert.equal(apiCalls.length, 0);
  });

  it("deletes a switched-off rule through the API", async () => {
    cookieJar.set("tastylife_lang", { value: "en" });
    apiAnswers(() => ({ status: 204 }));
    const form = new FormData();
    form.set("id", "11111111-2222-3333-4444-555555555555");

    const result = await decisions.deleteFeeRule(null, form);

    assert.equal(result.ok, true);
    assert.equal(apiCalls[0].method, "DELETE");
    assert.equal(apiCalls[0].path, "/admin/pricing/fee-rules/11111111-2222-3333-4444-555555555555");
  });
});
