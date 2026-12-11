/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext } from "./support/next.ts";
import { click, render, settle, submit, type, type Rendered } from "./support/dom.tsx";

/**
 * Admin console pages and components, rendered from what the API answers
 * (tracker AP-21). The API is stood in for at `fetch`, so each page goes
 * through its real data loading, translation and components.
 */
let DriverPage: typeof import("../src/app/(console)/drivers/[driver]/page.tsx").default;
let AccountsPage: typeof import("../src/app/(console)/accounts/page.tsx").default;
let PromotionEdit: typeof import("../src/components/promotion-edit.tsx").PromotionEdit;
let PromotionCreate: typeof import("../src/components/promotion-create.tsx").PromotionCreate;
let KycDecision: typeof import("../src/components/kyc-decision.tsx").KycDecision;

before(async () => {
  DriverPage = (await import("../src/app/(console)/drivers/[driver]/page.tsx")).default;
  AccountsPage = (await import("../src/app/(console)/accounts/page.tsx")).default;
  ({ PromotionEdit } = await import("../src/components/promotion-edit.tsx"));
  ({ PromotionCreate } = await import("../src/components/promotion-create.tsx"));
  ({ KycDecision } = await import("../src/components/kyc-decision.tsx"));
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

/** A driver exactly as GET /admin/drivers/{driver} sends it. */
function driverAnswer(withDocuments: boolean) {
  return {
    id: "d-1",
    name: "Patrick Mulumba",
    phone: "+243900000001",
    managed_by: "tastylife",
    kyc_status: "pending",
    kyc_reason: null,
    kyc_decided_at: null,
    availability: "offline",
    is_online: false,
    suspended: false,
    vehicle: { type: "moto", plate: "KN 4821" },
    location: null,
    active_delivery: null,
    vehicles: [{ id: "v-1", type: "moto", plate: "KN 4821", active: true }],
    kyc_history: [
      { from: "rejected", to: "pending", reason: "New licence sent", occurred_at: "2026-12-01T09:00:00+00:00" },
    ],
    devices: [
      {
        platform: "huawei",
        model: "HUAWEI nova 11",
        os_version: "Android 12",
        app_version: "1.0.0",
        push: true,
        push_service: "hms",
        signed_up_on: true,
        last_seen_at: "2026-12-01T09:00:00+00:00",
      },
    ],
    ...(withDocuments
      ? {
          documents: [
            { id: "doc-1", type: "licence", status: "pending", reviewed_at: null, reference: "doc-1" },
          ],
        }
      : {}),
  };
}

async function renderDriverPage(): Promise<Rendered> {
  const page = await DriverPage({ params: Promise.resolve({ driver: "d-1" }) });
  return render(page);
}

describe("a driver's page (NF-128)", () => {
  it("shows the terms the driver accepted and where they are paid, masked (G-121)", async () => {
    apiAnswers(() => ({ body: { data: {
      ...driverAnswer(false),
      agreement: { version_in_force: "v2", accepted_version: "v1", accepted_at: "2026-12-01T09:00:00+00:00", accepted_ip: "197.157.0.10", accepted_device: "install-77", must_accept: true },
      payout_account: { in_use: "M-Pesa ••• 4521", waiting: "Rawbank ••• 8901" },
    } } }));
    view = await renderDriverPage();

    assert.match(view.text(), /Version v1/);
    assert.match(view.text(), /Must accept v2 to go online/);
    assert.match(view.text(), /M-Pesa ••• 4521/);
    assert.match(view.text(), /Change waiting: Rawbank ••• 8901/);
  });

  it("shows the email given when applying, marked unverified (review L6)", async () => {
    apiAnswers(() => ({ body: { data: { ...driverAnswer(false), contact_email: "patrick@example.test" } } }));
    view = await renderDriverPage();

    assert.match(view.text(), /patrick@example\.test \(unverified\)/);
  });

  it("shows the documents by their type, with a link to open each", async () => {
    apiAnswers(() => ({ body: { data: driverAnswer(true) } }));
    view = await renderDriverPage();

    assert.equal(apiCalls[0].path, "/admin/drivers/d-1");
    assert.match(view.text(), /Driving licence/);
    assert.ok(view.get('a[href="/documents/d-1/doc-1"]'));
    assert.doesNotMatch(view.text(), /undefined/);
  });

  it("lists the driver's phones: system, model, versions and whether notifications reach them", async () => {
    apiAnswers(() => ({ body: { data: driverAnswer(false) } }));
    view = await renderDriverPage();

    assert.match(view.text(), /Phones/);
    assert.match(view.text(), /Huawei · HUAWEI nova 11 · Android 12 · v1\.0\.0/);
    assert.match(view.text(), /Notifications on/);
    assert.match(view.text(), /Sign-up phone/);
  });

  it("does not crash for an administrator the API sends no documents to, and says why", async () => {
    apiAnswers(() => ({ body: { data: driverAnswer(false) } }));
    view = await renderDriverPage();

    assert.match(view.text(), /shown only to administrators who review them/);
    assert.match(view.text(), /Patrick Mulumba/);
  });

  it("shows the verification history the API keeps: from, to, when and why", async () => {
    apiAnswers(() => ({ body: { data: driverAnswer(true) } }));
    view = await renderDriverPage();

    const row = view.byText("New licence sent", "tr");
    assert.match(row.textContent ?? "", /Rejected/);
    assert.match(row.textContent ?? "", /Being checked/);
    // 09:00 UTC is 10:00 in Kinshasa.
    assert.match(row.textContent ?? "", /10:00/);
  });

  it("says the driver could not be loaded instead of showing an empty page", async () => {
    apiAnswers(() => apiError(404, "NOT_FOUND", "Nothing with that id, or not yours."));
    view = await renderDriverPage();

    assert.match(view.text(), /Nothing with that id, or not yours\./);
  });
});

describe("the verification decision (AP-02)", () => {
  it("cannot approve a driver who sent no documents", async () => {
    view = await render(<KycDecision driverId="d-1" current="pending" hasDocuments={false} />);

    const approve = view.byText("Approve", "option") as HTMLOptionElement;
    assert.equal(approve.disabled, true);
  });

  it("chooses nothing in advance, so one click cannot approve anybody", async () => {
    view = await render(<KycDecision driverId="d-1" current="pending" hasDocuments />);

    assert.equal((view.get("#decision") as HTMLSelectElement).value, "");
    assert.equal(view.container.querySelector('button[type="submit"]'), null);
  });
});

describe("promotion forms (AP-15, G-164)", () => {
  it("the edit form fills its boxes in Kinshasa time and remembers what they started with", async () => {
    view = await render(
      <PromotionEdit promotionId="p-1" priority={50} startsAt="2026-12-24T09:00:45Z" endsAt={null} finished={false} />,
    );

    assert.equal((view.get('input[name="starts_at"]') as HTMLInputElement).value, "2026-12-24T10:00");
    assert.equal((view.get('input[name="ends_at"]') as HTMLInputElement).value, "");
    assert.equal((view.get('input[name="original_starts_at"]') as HTMLInputElement).value, "2026-12-24T09:00:45Z");
    assert.match(view.text(), /Kinshasa time/);
  });

  it("a finished promotion cannot be edited", async () => {
    view = await render(
      <PromotionEdit promotionId="p-1" priority={50} startsAt="2026-12-24T09:00:00Z" endsAt="2026-12-25T09:00:00Z" finished />,
    );

    assert.equal(view.container.querySelector("form"), null);
  });

  it("saving an untouched edit form sends only the priority", async () => {
    view = await render(
      <PromotionEdit promotionId="p-1" priority={50} startsAt="2026-12-24T09:00:45Z" endsAt={null} finished={false} />,
    );

    await type(view.get('input[name="priority"]'), "70");
    await submit(view.get("form"));
    await settle();

    assert.equal(`${apiCalls[0].method} ${apiCalls[0].path}`, "PATCH /admin/promotions/p-1");
    assert.deepEqual(apiCalls[0].body, { priority: 70 });
  });

  it("the create form says its times are Kinshasa time", async () => {
    view = await render(<PromotionCreate restaurants={[{ id: "r-1", name: "Burger Lab" }]} />);

    assert.match(view.byText("Starts (Kinshasa time)", "label").textContent ?? "", /Kinshasa/);
    assert.match(view.byText("Ends (Kinshasa time, empty for no end)", "label").textContent ?? "", /Kinshasa/);
  });
});

describe("the details panel opens", () => {
  it("lets an administrator open the edit form", async () => {
    view = await render(
      <PromotionEdit promotionId="p-1" priority={50} startsAt="2026-12-24T09:00:00Z" endsAt={null} finished={false} />,
    );
    await click(view.get("summary"));
    assert.ok(view.get('input[name="priority"]'));
  });
});

describe("account search (PR #53 review, finding 7)", () => {
  it("shows a driver by the email they gave, marked unverified, never a placeholder", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/admin/accounts")
        ? { body: { data: [{
            id: "u-1", name: "Patrick Mbuyi", email: null, contact_email: "patrick@example.test", phone: "+243850000042",
            role: "driver", suspended: false, suspended_reason: null, deleted: false, two_factor_enabled: false, live_sessions: 1,
          }] } }
        : { body: { data: { user: { id: "admin-1", name: "Ops", permissions: [] } } } },
    );
    view = await render(await AccountsPage({ searchParams: Promise.resolve({ q: "patrick" }) }));

    assert.match(view.text(), /patrick@example\.test \(unverified\)/);
    assert.doesNotMatch(view.text(), /\.invalid/);
  });

  it("says a customer's contact details are partly hidden, and shows them as the API masked them (NF-169)", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/admin/accounts")
        ? { body: { data: [{
            id: "u-3", name: "Didier Mbuyi", email: "d•••@example.cd", contact_email: null, phone: "••••••••4567", contact_masked: true,
            role: "customer", suspended: false, suspended_reason: null, deleted: false, two_factor_enabled: false, live_sessions: 1,
          }] } }
        : { body: { data: { user: { id: "admin-1", name: "Ops", permissions: [] } } } },
    );
    view = await render(await AccountsPage({ searchParams: Promise.resolve({ q: "didier" }) }));

    assert.match(view.text(), /d•••@example\.cd/);
    assert.match(view.text(), /partly hidden in this list/);
  });

  it("shows an account its owner deleted as deleted, with no actions (NF-166)", async () => {
    apiAnswers((call) =>
      call.path.startsWith("/admin/accounts")
        ? { body: { data: [{
            id: "u-2", name: "Deleted customer", email: null, contact_email: null, phone: null, role: "customer",
            suspended: true, suspended_reason: "Account deleted by the customer", deleted: true, two_factor_enabled: false, live_sessions: 0,
          }] } }
        : { body: { data: { user: { id: "admin-1", name: "Ops", permissions: [] } } } },
    );
    view = await render(await AccountsPage({ searchParams: Promise.resolve({ q: "deleted" }) }));

    assert.match(view.text(), /Deleted by its owner/);
    assert.doesNotMatch(view.text(), /Suspended/);
    assert.doesNotMatch(view.text(), /Reinstate/);
  });
});
