/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * A customer's problem report in the console (plan S2): its support case
 * with the time an answer is due, and the photos sent with it, each opened
 * through the console's own audited route.
 */
let DisputePage: typeof import("../src/app/(console)/disputes/[dispute]/page.tsx").default;

before(async () => {
  DisputePage = (await import("../src/app/(console)/disputes/[dispute]/page.tsx")).default;
});

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_admin_session", { value: "tok-1" });
  cookieJar.set("tastylife_lang", { value: "en" });
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const DISPUTE = "22222222-2222-2222-2222-222222222222";
const PHOTO = "33333333-3333-3333-3333-333333333333";

const dispute = {
  id: DISPUTE,
  order_id: null,
  order_reference: "TL-AB12CD",
  restaurant: "Burger Lab",
  opened_by_party: "customer",
  reason_code: "quality",
  reason: "Food quality",
  description: "Cold and soggy.",
  status: "open",
  assigned_to: null,
  resolution_code: null,
  resolution_amount_minor: null,
  currency: "CDF",
  order_total_minor: 1000000,
  created_at: "2026-12-12T10:00:00+00:00",
  resolved_at: null,
  events: [],
};

describe("a customer's report (plan S2)", () => {
  it("names its case and when an answer is due, and shows the photos through the console", async () => {
    apiAnswers(() => ({
      body: {
        data: {
          ...dispute,
          case: {
            id: "c-1",
            reference: "SC-7Q2X",
            status: "open",
            respond_by: "2026-12-12T14:00:00+00:00",
            resolve_by: "2026-12-14T10:00:00+00:00",
            first_response_at: null,
            response_breached: true,
          },
          photos: [
            { id: PHOTO, size_bytes: 120000, added_at: "2026-12-12T10:01:00+00:00", removed_at: null },
            { id: "44444444-4444-4444-4444-444444444444", size_bytes: 0, added_at: "2026-09-01T10:00:00+00:00", removed_at: "2026-12-01T03:35:00+00:00" },
          ],
        },
      },
    }));

    view = await render(await DisputePage({ params: Promise.resolve({ dispute: DISPUTE }) }));

    assert.match(view.text(), /Support case SC-7Q2X/);
    assert.match(view.text(), /First answer due/);
    assert.match(view.text(), /First answer overdue/);
    assert.match(view.text(), /Customer’s photos/);
    // Through the console's own authenticated route, never a signed link.
    assert.equal(view.get("img").getAttribute("src"), `/dispute-photo/${DISPUTE}/${PHOTO}`);
    assert.equal(view.container.querySelectorAll("img").length, 1);
    assert.match(view.text(), /Photo 2 was deleted .* under the retention rules/);
  });

  it("shows neither from an API that does not send them", async () => {
    apiAnswers(() => ({ body: { data: dispute } }));

    view = await render(await DisputePage({ params: Promise.resolve({ dispute: DISPUTE }) }));

    assert.match(view.text(), /Cold and soggy/);
    assert.doesNotMatch(view.text(), /Support case/);
    assert.doesNotMatch(view.text(), /Customer’s photos/);
  });
});

describe("the console's report-photo route", () => {
  it("fetches the photo with the administrator's session, from the audited admin endpoint", async () => {
    const { GET } = await import("../src/app/dispute-photo/[dispute]/[photo]/route.ts");
    apiAnswers(() => ({ body: { data: null } }));

    const response = await GET({} as never, { params: Promise.resolve({ dispute: DISPUTE, photo: PHOTO }) });

    assert.equal(response.status, 200);
    assert.equal(apiCalls.at(-1)?.path, `/admin/disputes/${DISPUTE}/photos/${PHOTO}`);
    assert.match(response.headers.get("Cache-Control") ?? "", /no-store/);
  });

  it("refuses anything but ids, and anyone without a session", async () => {
    const { GET } = await import("../src/app/dispute-photo/[dispute]/[photo]/route.ts");

    assert.equal((await GET({} as never, { params: Promise.resolve({ dispute: DISPUTE, photo: "../../orders" }) })).status, 404);
    assert.equal((await GET({} as never, { params: Promise.resolve({ dispute: "x", photo: PHOTO }) })).status, 404);
    cookieJar.delete("tastylife_admin_session");
    assert.equal((await GET({} as never, { params: Promise.resolve({ dispute: DISPUTE, photo: PHOTO }) })).status, 404);
  });
});
