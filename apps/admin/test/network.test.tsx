/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Network access to the admin console (docs/ops/admin-vpn.md). */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let NetworkPage: Page<Record<string, never>>;
let ConsoleLayout: Page<{ children: React.ReactNode }>;
let actions: typeof import("../src/lib/network-actions.ts");

before(async () => {
  NetworkPage = (await import("../src/app/(console)/network/page.tsx")).default as unknown as Page<Record<string, never>>;
  ConsoleLayout = (await import("../src/app/(console)/layout.tsx")).default as unknown as Page<{ children: React.ReactNode }>;
  actions = await import("../src/lib/network-actions.ts");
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

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.append(key, value);
  return data;
}

const last = () => apiCalls[apiCalls.length - 1];

const network = {
  your_address: "203.0.113.5",
  enforced: true,
  vpn_range: "10.8.0.0/24",
  fixed_ranges: ["203.0.113.0/24"],
  allowances: [
    {
      id: "a-vpn", cidr: "10.8.0.0/24", label: "Admin VPN", source: "vpn", added_by: null, created_at: "2026-12-01T10:00:00Z",
      expires_at: null, revoked_at: null, revoked_by: null, revoke_reason: null, in_force: true, covers_vpn: true,
    },
    {
      id: "a-1", cidr: "198.51.100.9/32", label: "Access request: Marie (marie@tastylife.test)", source: "request", added_by: "Jean",
      created_at: "2026-12-09T10:00:00Z", expires_at: "2026-12-10T10:00:00Z", revoked_at: null, revoked_by: null, revoke_reason: null,
      in_force: true, covers_vpn: false,
    },
  ],
  ended: [
    {
      id: "a-0", cidr: "192.0.2.0/24", label: "Old office", source: "manual", added_by: "Jean", created_at: "2026-11-01T10:00:00Z",
      expires_at: null, revoked_at: "2026-12-02T10:00:00Z", revoked_by: "Jean", revoke_reason: "Moved", in_force: false, covers_vpn: false,
    },
  ],
  waiting: [
    {
      id: "r-1", status: "waiting", address: "198.51.100.44", user_agent: "Firefox", requester: { id: "u-2", name: "Paul", email: "paul@tastylife.test" },
      is_yours: false, requested_at: "2026-12-10T09:00:00Z", confirmed_at: "2026-12-10T09:02:00Z", decided_at: null, decided_by: null, decision_reason: null,
    },
    {
      id: "r-2", status: "waiting", address: "198.51.100.45", user_agent: null, requester: { id: "u-1", name: "Me", email: "me@tastylife.test" },
      is_yours: true, requested_at: "2026-12-10T09:00:00Z", confirmed_at: "2026-12-10T09:02:00Z", decided_at: null, decided_by: null, decision_reason: null,
    },
  ],
  recent: [],
  durations: ["24h", "7d", "permanent"],
};

describe("network access (docs/ops/admin-vpn.md)", () => {
  it("lists who may open the console and the requests waiting, with a way to decide", async () => {
    apiAnswers(() => ({ body: { data: network } }));

    view = await render(await NetworkPage({}));
    const text = view.text();

    assert.match(text, /Your address right now:\s*203\.0\.113\.5/);
    assert.match(text, /10\.8\.0\.0\/24/);
    assert.match(text, /the admin VPN: always allowed/);
    assert.match(text, /203\.0\.113\.0\/24/);
    assert.match(text, /198\.51\.100\.9\/32/);
    assert.match(text, /Approved request/);
    assert.match(text, /Holds the admin VPN's range/);
    assert.match(text, /Old office/);
    assert.match(text, /removed by Jean/);

    // Paul's request can be decided; my own cannot.
    assert.match(text, /Paul \(paul@tastylife\.test\)/);
    assert.match(text, /Allow for 24 hours/);
    assert.match(text, /Allow for 7 days/);
    assert.match(text, /Allow permanently/);
    assert.match(text, /Deny/);
    assert.match(text, /This is your own request/);
    assert.equal((text.match(/Allow for 24 hours/g) ?? []).length, 1);
  });

  it("asks before removing an entry", async () => {
    apiAnswers(() => ({ body: { data: network } }));
    view = await render(await NetworkPage({}));

    const removeButtons = [...view.container.querySelectorAll("button")].filter((b) => b.textContent === "Remove");
    assert.equal(removeButtons.length, 2);

    const { act } = await import("react");
    await act(async () => {
      removeButtons[0]!.click();
    });

    // The first click only arms the button; nothing was sent.
    assert.equal(apiCalls.filter((c) => c.method === "DELETE").length, 0);
    assert.ok([...view.container.querySelectorAll("button")].some((b) => /^Yes/.test(b.textContent ?? "")));
  });

  it("says when the server has no fixed addresses, so the list does nothing", async () => {
    apiAnswers(() => ({ body: { data: { ...network, enforced: false } } }));
    view = await render(await NetworkPage({}));

    assert.match(view.text(), /open to every address/);
  });

  it("speaks French", async () => {
    cookieJar.set("tastylife_lang", { value: "fr" });
    apiAnswers(() => ({ body: { data: network } }));
    view = await render(await NetworkPage({}), "fr");

    assert.match(view.text(), /Accès réseau/);
    assert.match(view.text(), /Autoriser 24 heures/);
  });

  it("adds an address with a note and an end date, once per click", async () => {
    apiAnswers(() => ({ status: 201, body: { data: {} } }));

    const refused = await actions.addAllowance(null, form({ cidr: "", label: "Office" }));
    assert.equal(refused.ok, false);
    assert.equal(apiCalls.length, 0);

    const result = await actions.addAllowance(null, form({ cidr: "198.51.100.0/24", label: "Branch", expires_on: "2026-12-31", form_id: "abcdefgh-1234" }));

    assert.equal(result.ok, true);
    assert.equal(last()?.method, "POST");
    assert.equal(last()?.path, "/admin/network/allowances");
    assert.deepEqual(last()?.body, { cidr: "198.51.100.0/24", label: "Branch", expires_at: "2026-12-31T23:59:59Z" });
    // A double click adds one entry.
    assert.ok(last()?.headers["Idempotency-Key"] || last()?.headers["idempotency-key"]);
    assert.ok(revalidated.includes("/network"));
  });

  it("shows why a removal was refused", async () => {
    apiAnswers(() =>
      apiError(422, "VALIDATION_FAILED", "Check the form.", {
        allowance: ["This is the last entry for the admin VPN (10.8.0.0/24); it cannot be removed."],
      }),
    );

    const result = await actions.removeAllowance(null, form({ id: "a-vpn", reason: "Tidy up" }));

    assert.equal(last()?.method, "DELETE");
    assert.equal(last()?.path, "/admin/network/allowances/a-vpn");
    assert.deepEqual(last()?.body, { reason: "Tidy up" });
    assert.equal(result.ok, false);
    assert.match(result.message, /last entry for the admin VPN/);
  });

  it("approves for the time chosen, or denies with a reason", async () => {
    apiAnswers(() => ({ body: { data: {} } }));

    const week = await actions.decideRequest(null, form({ id: "r-1", decision: "7d" }));
    assert.equal(week.ok, true);
    assert.equal(last()?.path, "/admin/network/requests/r-1/approve");
    assert.deepEqual(last()?.body, { duration: "7d" });

    const denied = await actions.decideRequest(null, form({ id: "r-1", decision: "deny", reason: "Use the VPN" }));
    assert.equal(denied.ok, true);
    assert.equal(last()?.path, "/admin/network/requests/r-1/deny");
    assert.deepEqual(last()?.body, { reason: "Use the VPN" });

    const calls = apiCalls.length;
    const odd = await actions.decideRequest(null, form({ id: "r-1", decision: "forever" }));
    assert.equal(odd.ok, false);
    assert.equal(apiCalls.length, calls);
  });

  it("tells the administrators who decide that a request is waiting, and only them", async () => {
    const me = (permissions: string[]) => ({
      user: { id: "u-1", name: "Jean", role: "tastylife_admin", role_label: "Administrator", permissions, two_factor_enabled: true, two_factor_required: false },
    });

    apiAnswers((call) => ({
      body: { data: call.path === "/auth/me" ? me(["admin.dashboard.view", "admin.network.manage"]) : call.path === "/admin/network/waiting" ? { count: 2 } : null },
    }));
    view = await render(await ConsoleLayout({ children: <p>page</p> }));
    assert.match(view.text(), /2 requests to use the console from new addresses are waiting/);
    // Network access sits under "Cities, team, settings" in the menu (portal redesign).
    assert.match(view.text(), /Cities, team, settings/);
    await view.unmount();

    resetNext();
    cookieJar.set("tastylife_admin_session", { value: "tok-1" });
    cookieJar.set("tastylife_lang", { value: "en" });
    apiAnswers((call) => ({ body: { data: call.path === "/auth/me" ? me(["admin.dashboard.view"]) : { count: 2 } } }));
    view = await render(await ConsoleLayout({ children: <p>page</p> }));
    assert.doesNotMatch(view.text(), /waiting for a decision/);
    assert.doesNotMatch(view.text(), /Network access/);
    assert.ok(!apiCalls.some((c) => c.path === "/admin/network/waiting"));
  });
});
