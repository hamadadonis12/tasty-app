/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** App settings and the status page (enterprise gaps A8). */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let SettingsPage: Page<Record<string, never>>;
let StatusPage: Page<Record<string, never>>;
let actions: typeof import("../src/lib/app-settings-actions.ts");

before(async () => {
  SettingsPage = (await import("../src/app/(console)/app-settings/page.tsx")).default as unknown as Page<Record<string, never>>;
  StatusPage = (await import("../src/app/(console)/status-page/page.tsx")).default as unknown as Page<Record<string, never>>;
  actions = await import("../src/lib/app-settings-actions.ts");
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

const limits = { minimum: "1.0.0", latest: "1.1.0", force: true, store_url: null };
const settings = {
  settings: {
    flags: ["in-app-calls"],
    versions: { customer: { android: limits, ios: limits }, driver: { android: limits, ios: limits } },
    maintenance: { customer: false, driver: true, message_en: "Back soon.", message_fr: "De retour bientôt.", until: null },
    support: { phone: "+243800000000", email: null, whatsapp: null },
  },
  known_flags: [
    { name: "in-app-calls", description: "Calls inside the apps." },
    { name: "grouped-deliveries", description: "Two orders at once." },
  ],
  preview: {},
};

function form(fields: [string, string][]): FormData {
  const data = new FormData();
  for (const [key, value] of fields) data.append(key, value);
  return data;
}

describe("app settings", () => {
  it("shows versions per app and phone, maintenance and the flags the apps see", async () => {
    apiAnswers(() => ({ body: { data: settings } }));
    view = await render(await SettingsPage({}));
    const text = view.text();

    assert.match(text, /Customer app · Android/);
    assert.match(text, /Driver app · iPhone/);
    assert.match(text, /Driver app in maintenance/);
    const flag = view.container.querySelector<HTMLInputElement>('input[name="flags"][value="grouped-deliveries"]');
    assert.equal(flag?.checked, false);
    assert.equal(view.container.querySelector<HTMLInputElement>('input[name="maintenance.driver"]')?.checked, true);
  });

  it("sends the whole form, with unticked boxes as off and a Kinshasa time as UTC", async () => {
    const fields: [string, string][] = [];
    for (const app of ["customer", "driver"]) {
      for (const platform of ["android", "ios"]) {
        fields.push([`${app}.${platform}.minimum`, "1.2.0"], [`${app}.${platform}.latest`, "1.3.0"]);
      }
    }
    fields.push(["customer.android.force", "on"], ["maintenance.customer", "on"], ["maintenance.message_en", "Soon."], ["maintenance.message_fr", "Bientôt."]);
    fields.push(["maintenance.until", "2026-12-12T10:00"], ["flags", "in-app-calls"], ["support.phone", "+243800000000"]);

    const result = await actions.saveAppSettings(null, form(fields));
    assert.ok(result.ok);
    const body = apiCalls[0].body as {
      versions: Record<string, Record<string, { force: boolean }>>;
      maintenance: { driver: boolean; until: string | null };
      flags: string[];
    };
    assert.equal(apiCalls[0].method, "PUT");
    assert.equal(body.versions.customer.android.force, true);
    assert.equal(body.versions.customer.ios.force, false);
    assert.equal(body.maintenance.driver, false);
    assert.equal(body.maintenance.until, "2026-12-12T09:00:00.000Z");
    assert.deepEqual(body.flags, ["in-app-calls"]);
    assert.deepEqual(revalidated, ["/app-settings"]);

    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Check.", { "versions.driver.ios.latest": ["The latest version cannot be lower than the minimum version."] }));
    assert.deepEqual(await actions.saveAppSettings(null, form(fields)), { ok: false, message: "The latest version cannot be lower than the minimum version." });
  });
});

describe("status page", () => {
  const status = {
    updated_at: "2026-12-12T10:00:00Z",
    overall: "partial_outage",
    components: [
      { key: "api", name: { en: "App and website", fr: "Application et site" }, state: "operational", note: null },
      { key: "payments", name: { en: "Payments", fr: "Paiements" }, state: "partial_outage", note: null },
    ],
    incidents: [
      {
        id: "44444444-4444-4444-8444-444444444444", title: { en: "Payments delayed", fr: "Paiements retardés" }, impact: "minor", status: "investigating",
        components: ["payments"], started_at: "2026-12-12T09:00:00Z", resolved_at: null,
        updates: [{ status: "investigating", body: { en: "Looking into it.", fr: "Nous regardons." }, at: "2026-12-12T09:00:00Z" }],
      },
    ],
    firing_alerts: [{ alertname: "PaymentFailures", component: "payments", severity: "sev2", summary: "Many failed payments", starts_at: "2026-12-12T09:00:00Z" }],
    overrides: { api: { state: null, note: null }, payments: { state: null, note: null } },
    webhook_configured: false,
  };

  it("shows each component, the alerts behind it and the open notes", async () => {
    apiAnswers(() => ({ body: { data: status } }));
    view = await render(await StatusPage({}));
    const text = view.text();

    assert.match(text, /Overall:\s*Partly down/);
    assert.match(text, /PaymentFailures \(sev2\) Many failed payments/);
    assert.match(text, /Payments delayed/);
    assert.match(text, /Looking into it\./);
    assert.match(text, /Automatic alerts are not connected yet/);
  });

  it("publishes a note only in both languages and with a component", async () => {
    const base: [string, string][] = [["title_en", "Slow"], ["title_fr", "Lent"], ["impact", "minor"], ["status", "investigating"], ["body_en", "Slow."], ["body_fr", "Lent."]];

    assert.equal((await actions.openIncident(null, form(base))).ok, false);
    assert.equal((await actions.openIncident(null, form([...base.filter(([k]) => k !== "title_fr"), ["components", "api"]]))).ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ status: 201, body: { data: {} } }));
    assert.ok((await actions.openIncident(null, form([...base, ["components", "api"]]))).ok);
    assert.deepEqual((apiCalls[0].body as { components: string[] }).components, ["api"]);
    assert.match(String(apiCalls[0].headers["Idempotency-Key"] ?? apiCalls[0].headers["idempotency-key"]), /^[0-9a-f]{64}$/);

    assert.ok((await actions.overrideComponent(null, form([["component", "payments"], ["state", ""], ["note", ""]]))).ok);
    assert.equal(apiCalls[1].path, "/admin/status-page/components/payments");
    assert.deepEqual(apiCalls[1].body, { state: null, note: null });
  });
});
