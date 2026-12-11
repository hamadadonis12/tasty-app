/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";
import { translatorFor } from "../src/lib/i18n/translate.ts";

/**
 * An order's in-app calls on the console (docs/ops/in-app-calls.md): who
 * called whom, when and for how long. No recording exists, and no number.
 */
let CallLog: typeof import("../src/components/call-log.tsx").CallLog;
let callLength: typeof import("../src/components/call-log.tsx").callLength;

before(async () => {
  ({ CallLog, callLength } = await import("../src/components/call-log.tsx"));
});

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_admin_session", { value: "tok-1" });
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const ORDER = "11111111-2222-3333-4444-555555555555";

describe("an order's in-app calls", () => {
  it("lists who called whom, the outcome and the length", async () => {
    apiAnswers(() => ({
      body: {
        data: [
          { id: "c-1", caller: "driver", caller_name: "Patrick", callee_name: "Jérôme", status: "ended", end_reason: "hangup", ended_by: "customer", started_at: "2026-12-11T12:00:00+00:00", answered_at: "2026-12-11T12:00:05+00:00", ended_at: "2026-12-11T12:01:40+00:00", duration_seconds: 95 },
          { id: "c-2", caller: "customer", caller_name: "Jérôme", callee_name: "Patrick", status: "missed", end_reason: "no_answer", ended_by: "system", started_at: "2026-12-11T12:05:00+00:00", answered_at: null, ended_at: "2026-12-11T12:05:45+00:00", duration_seconds: null },
        ],
      },
    }));

    view = await render(await CallLog({ orderId: ORDER, t: translatorFor("en"), locale: "en" }));
    const text = view.container.textContent ?? "";

    assert.equal(apiCalls[0]?.path, `/admin/orders/${ORDER}/calls`);
    assert.match(text, /Patrick \(driver\) called Jérôme \(customer\)/);
    assert.match(text, /Answered/);
    assert.match(text, /1:35/);
    assert.match(text, /Not answered/);
    assert.match(text, /Nothing is recorded/);
  });

  it("says when there are none, and when they cannot be read, without breaking the page", async () => {
    apiAnswers(() => ({ body: { data: [] } }));
    view = await render(await CallLog({ orderId: ORDER, t: translatorFor("fr"), locale: "fr" }));
    assert.match(view.container.textContent ?? "", /Aucun appel/);
    await view.unmount();

    apiAnswers(() => apiError(403, "FORBIDDEN", "No."));
    view = await render(await CallLog({ orderId: ORDER, t: translatorFor("en"), locale: "en" }));
    assert.match(view.container.textContent ?? "", /could not be loaded/);
  });

  it("formats a length as minutes and seconds", () => {
    assert.equal(callLength(95), "1:35");
    assert.equal(callLength(5), "0:05");
    assert.equal(callLength(null), "—");
  });
});
