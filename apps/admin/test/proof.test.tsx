/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";
import { proofPhotoRule } from "../src/lib/proof-photo-rule.ts";
import { translatorFor } from "../src/lib/i18n/translate.ts";

/**
 * Proof of delivery in the console (feature #41): the photo, by its
 * short-lived link, on the dispute page where "it never arrived" is asked;
 * and the city's rule for requiring one.
 */
let DisputePage: typeof import("../src/app/(console)/disputes/[dispute]/page.tsx").default;
let DeliveryProof: typeof import("../src/components/delivery-proof.tsx").DeliveryProof;

before(async () => {
  DisputePage = (await import("../src/app/(console)/disputes/[dispute]/page.tsx")).default;
  ({ DeliveryProof } = await import("../src/components/delivery-proof.tsx"));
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

const dispute = {
  id: "dp-1",
  order_id: "o-1",
  order_reference: "TL-AB12CD",
  restaurant: "Burger Lab",
  opened_by_party: "customer",
  reason_code: "not_delivered",
  reason: "Never arrived",
  description: "I was home all evening.",
  status: "open",
  assigned_to: null,
  resolution_code: null,
  resolution_amount_minor: null,
  currency: "CDF",
  order_total_minor: 1000000,
  created_at: "2026-12-03T18:00:00+00:00",
  resolved_at: null,
  events: [],
};

describe("proof of delivery on a dispute (feature #41)", () => {
  it("shows the driver's photo from the order, marked when it was left at the door", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/admin/disputes/")
        ? { body: { data: dispute } }
        : {
            body: {
              data: {
                deliveries: [
                  {
                    id: "dl-1",
                    stage: "delivered",
                    stage_label: "Delivered",
                    driver: "Patrick",
                    proof: {
                      taken_at: "2026-12-03T17:40:00+00:00",
                      left_at_door: true,
                      has_photo: true,
                      // The API gives the console no link (review A1).
                      photo_url: null,
                      photo_expires_at: null,
                      removed_at: null,
                    },
                  },
                ],
              },
            },
          },
    );

    view = await render(await DisputePage({ params: Promise.resolve({ dispute: "dp-1" }) }));

    assert.deepEqual(apiCalls.map((c) => c.path), ["/admin/disputes/dp-1", "/admin/orders/o-1"]);
    assert.match(view.text(), /Proof of delivery/);
    assert.match(view.text(), /Left at the door/);
    // Through the console's own authenticated route, never a host-bound link.
    assert.equal(view.get("img").getAttribute("src"), "/delivery-proof/dl-1");
  });

  it("still shows the dispute when the order cannot be read", async () => {
    apiAnswers((call) => (call.path.startsWith("/admin/disputes/") ? { body: { data: dispute } } : { status: 403, body: { error: { code: "FORBIDDEN", message: "No" } } }));

    view = await render(await DisputePage({ params: Promise.resolve({ dispute: "dp-1" }) }));

    assert.match(view.text(), /I was home all evening/);
    assert.doesNotMatch(view.text(), /Proof of delivery/);
  });
});

describe("the proof component", () => {
  it("says when a photo was deleted under the retention rules", async () => {
    view = await render(
      <DeliveryProof
        deliveryId="dl-1"
        t={translatorFor("en")}
        locale="en"
        proof={{ taken_at: "2026-09-01T10:00:00+00:00", left_at_door: false, has_photo: false, photo_url: null, photo_expires_at: null, removed_at: "2026-12-01T03:30:00+00:00" }}
      />,
    );

    assert.match(view.text(), /Deleted .* under the retention rules/);
    assert.equal(view.container.querySelector("img"), null);
  });
});

describe("the console's proof-photo route (review A1)", () => {
  it("fetches the photo with the administrator's session, from the audited admin endpoint", async () => {
    const { GET } = await import("../src/app/delivery-proof/[delivery]/route.ts");
    apiAnswers(() => ({ body: { data: null } }));

    const id = "11111111-1111-1111-1111-111111111111";
    const response = await GET({} as never, { params: Promise.resolve({ delivery: id }) });

    assert.equal(response.status, 200);
    assert.equal(apiCalls.at(-1)?.path, `/admin/deliveries/${id}/proof-photo`);
    assert.match(response.headers.get("Cache-Control") ?? "", /no-store/);
  });

  it("refuses anything but a delivery id, and anyone without a session", async () => {
    const { GET } = await import("../src/app/delivery-proof/[delivery]/route.ts");

    assert.equal((await GET({} as never, { params: Promise.resolve({ delivery: "../admin" }) })).status, 404);
    cookieJar.delete("tastylife_admin_session");
    assert.equal(
      (await GET({} as never, { params: Promise.resolve({ delivery: "11111111-1111-1111-1111-111111111111" }) })).status,
      404,
    );
  });
});

describe("a city's proof-of-delivery rule", () => {
  it("is required, optional, or follows the platform, and left out when not asked", () => {
    const form = (value?: string) => {
      const f = new FormData();
      if (value) f.set("proof_photo_required", value);
      return f;
    };

    assert.deepEqual(proofPhotoRule(form("required")), { proof_photo_required: true });
    assert.deepEqual(proofPhotoRule(form("optional")), { proof_photo_required: false });
    assert.deepEqual(proofPhotoRule(form("platform")), { proof_photo_required: null });
    assert.deepEqual(proofPhotoRule(form()), {});
  });
});
