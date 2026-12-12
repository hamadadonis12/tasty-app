/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * The Team page: administrators, their roles and cities, and the role
 * editor (tracker B1).
 */
let TeamPage: typeof import("../src/app/(console)/team/page.tsx").default;
let actions: typeof import("../src/lib/team-actions.ts");

before(async () => {
  TeamPage = (await import("../src/app/(console)/team/page.tsx")).default;
  actions = await import("../src/lib/team-actions.ts");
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

const SUPER = "11111111-1111-1111-1111-111111111111";
const SUPPORT = "22222222-2222-2222-2222-222222222222";
const CUSTOM = "33333333-3333-3333-3333-333333333333";
const LUBUMBASHI = "44444444-4444-4444-4444-444444444444";
const BEA = "55555555-5555-5555-5555-555555555555";

const form = (fields: Record<string, string | string[]>): FormData => {
  const data = new FormData();
  for (const [k, v] of Object.entries(fields)) for (const one of [v].flat()) data.append(k, one);
  return data;
};

const members = [
  {
    id: "me", name: "Aline Super", email: "aline@tastylife.test",
    roles: [{ id: SUPER, key: "super_admin", name: "Super admin" }], cities: [],
    last_sign_in_at: "2026-12-12T08:00:00+00:00", two_factor_enabled: true, suspended: false, is_you: true,
  },
  {
    id: BEA, name: "Bea Agent", email: "bea@tastylife.test",
    roles: [{ id: SUPPORT, key: "support_agent", name: "Support agent" }], cities: [{ id: LUBUMBASHI, name: "Lubumbashi" }],
    last_sign_in_at: null, two_factor_enabled: false, suspended: false, is_you: false,
  },
];

const catalogue = {
  roles: [
    { id: SUPER, key: "super_admin", name: "Super admin", description: "Everything.", system: true, permissions: ["admin.order.view", "admin.network.manage"], members: 1 },
    { id: SUPPORT, key: "support_agent", name: "Support agent", description: "Answers customers.", system: true, permissions: ["admin.order.view"], members: 1 },
    { id: CUSTOM, key: "custom_x", name: "Night desk", description: null, system: false, permissions: ["admin.order.view"], members: 0 },
  ],
  areas: [
    { area: "operations", permissions: [{ name: "admin.order.view", description: "View customers and orders", grantable: true }] },
    { area: "security", permissions: [{ name: "admin.network.manage", description: "Decide which network addresses may use the admin console", grantable: false }] },
  ],
  cities: [{ id: LUBUMBASHI, name: "Lubumbashi" }],
  limited_to_cities: false,
};

const answerTeam = () =>
  apiAnswers((call) => ({ body: { data: call.path === "/admin/team" ? members : catalogue } }));

describe("the Team page (B1)", () => {
  it("lists administrators with roles, cities, last sign-in and two-step login", async () => {
    answerTeam();
    view = await render(await TeamPage());

    assert.deepEqual(apiCalls.map((c) => c.path).sort(), ["/admin/team", "/admin/team/roles"]);
    const text = view.text();
    assert.match(text, /Aline Super/);
    assert.match(text, /All cities/);
    assert.match(text, /Only Lubumbashi/);
    assert.match(text, /Never signed in/);
    assert.match(text, /No two-step login/);
    assert.match(text, /Two-step login on/);
    assert.doesNotMatch(text, /undefined|NaN/);
    // No "deactivate" for yourself: only Bea has one.
    assert.equal(view.container.querySelectorAll('input[name="action"][value="deactivate"]').length, 1);
  });

  it("groups the permission checklist by area and greys out what the reader cannot give", async () => {
    answerTeam();
    view = await render(await TeamPage());

    assert.match(view.text(), /Orders and deliveries/);
    assert.match(view.text(), /Security and the team/);
    const network = [...view.container.querySelectorAll<HTMLInputElement>('input[name="permissions"][value="admin.network.manage"]')];
    assert.ok(network.length > 0);
    assert.ok(network.every((box) => box.disabled));
    assert.match(view.text(), /You do not have this yourself/);
    // Ready-made roles have no edit or delete; the team's own has both.
    assert.equal(view.container.querySelectorAll('input[name="role"]').length, 2);
  });

  it("sends roles and cities together, and every city when none is ticked", async () => {
    apiAnswers(() => ({ status: 204, body: { data: null } }));

    const done = await actions.updateAccess(null, form({ user: BEA, roles: [SUPPORT, CUSTOM] }));

    assert.equal(done.ok, true);
    assert.equal(apiCalls[0].method, "PUT");
    assert.equal(apiCalls[0].path, `/admin/team/members/${BEA}/access`);
    assert.deepEqual(apiCalls[0].body, { roles: [SUPPORT, CUSTOM], cities: [] });
    assert.ok(revalidated.includes("/team"));
  });

  it("shows the API's sentence when it refuses, not a list of permission names", async () => {
    apiAnswers(() => apiError(403, "FORBIDDEN", "This is the last active Super admin. Make someone else Super admin first.", {
      missing_permissions: ["admin.network.manage"],
    }));

    const refused = await actions.updateAccess(null, form({ user: "me", roles: [SUPPORT] }));

    assert.equal(refused.ok, false);
    assert.equal(refused.message, "This is the last active Super admin. Make someone else Super admin first.");
  });

  it("invites with roles and cities, and needs a role", async () => {
    const none = await actions.inviteAdministrator(null, form({ name: "Carl", email: "carl@tastylife.test" }));
    assert.equal(none.ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ status: 201, body: { data: { invitation_sent: true } } }));
    const sent = await actions.inviteAdministrator(null, form({ name: "Carl", email: "carl@tastylife.test", roles: SUPPORT, cities: LUBUMBASHI, form_id: "form-12345678" }));

    assert.equal(sent.ok, true);
    assert.equal(apiCalls[0].path, "/admin/administrators");
    assert.deepEqual(apiCalls[0].body, { name: "Carl", email: "carl@tastylife.test", roles: [SUPPORT], cities: [LUBUMBASHI] });
    assert.ok(apiCalls[0].headers["Idempotency-Key"] ?? apiCalls[0].headers["idempotency-key"]);
  });

  it("makes a new role with a duplicate-protection key, and edits an existing one", async () => {
    apiAnswers(() => ({ status: 201, body: { data: {} } }));

    const empty = await actions.saveRole(null, form({ name: "Night desk" }));
    assert.equal(empty.ok, false);

    await actions.saveRole(null, form({ name: "Night desk", permissions: ["admin.order.view"], form_id: "form-12345678" }));
    assert.equal(apiCalls[0].method, "POST");
    assert.equal(apiCalls[0].path, "/admin/team/roles");
    assert.deepEqual(apiCalls[0].body, { name: "Night desk", description: null, permissions: ["admin.order.view"] });
    assert.ok(apiCalls[0].headers["Idempotency-Key"] ?? apiCalls[0].headers["idempotency-key"]);

    await actions.saveRole(null, form({ role: CUSTOM, name: "Night desk", description: "Evenings", permissions: ["admin.order.view"] }));
    assert.equal(apiCalls[1].method, "PATCH");
    assert.equal(apiCalls[1].path, `/admin/team/roles/${CUSTOM}`);
  });

  it("deactivates with a reason through the account endpoint", async () => {
    const silent = await actions.setActive(null, form({ user: BEA, action: "deactivate", reason: "" }));
    assert.equal(silent.ok, false);

    apiAnswers(() => ({ body: { data: {} } }));
    const done = await actions.setActive(null, form({ user: BEA, action: "deactivate", reason: "Left the company" }));

    assert.equal(done.ok, true);
    assert.equal(apiCalls[0].path, `/admin/accounts/${BEA}/suspend`);
    assert.deepEqual(apiCalls[0].body, { reason: "Left the company" });
  });

  it("reads in French", async () => {
    cookieJar.set("tastylife_lang", { value: "fr" });
    answerTeam();
    view = await render(await TeamPage());

    assert.match(view.text(), /Toutes les villes/);
    assert.match(view.text(), /Jamais connecté/);
    assert.match(view.text(), /Commandes et livraisons/);
  });
});
