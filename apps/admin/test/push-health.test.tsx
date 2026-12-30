/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * Push health (owner request, 13 Dec 2026): the page says in plain words why
 * notifications do not arrive, and ready-made campaigns can be added as drafts.
 */
let PushHealthPage: typeof import("../src/app/(console)/push-health/page.tsx").default;
let MarketingPage: typeof import("../src/app/(console)/marketing/page.tsx").default;
let actions: typeof import("../src/lib/push-actions.ts");
let words: typeof import("../src/lib/push-words.ts");
let messages: typeof import("../src/lib/i18n/messages.ts");

before(async () => {
  PushHealthPage = (await import("../src/app/(console)/push-health/page.tsx")).default;
  MarketingPage = (await import("../src/app/(console)/marketing/page.tsx")).default;
  actions = await import("../src/lib/push-actions.ts");
  words = await import("../src/lib/push-words.ts");
  messages = await import("../src/lib/i18n/messages.ts");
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

const form = (values: Record<string, string>) => {
  const f = new FormData();
  for (const [k, v] of Object.entries(values)) f.append(k, v);
  return f;
};

const report = {
  ok: false,
  problems: ["fcm_missing", "apple_key_missing"],
  kafka: true,
  api_sender_configured: false,
  service: {
    instance: "push-1",
    started_at: "2026-12-13T08:00:00+00:00",
    reported_at: "2026-12-13T09:00:00+00:00",
    received_at: "2026-12-13T09:00:01+00:00",
    reading: true,
    silent: false,
    providers: { fcm: { configured: false, project_id: null }, hms: { configured: false }, apns: { configured: false, environment: "production" }, apns_voip: { configured: false } },
    counts: { notifications: 4, delivered: 0, failed: 4 },
    last_notification_at: null,
    last_failure: { at: "2026-12-13T08:59:00+00:00", service: "fcm", error: "not_configured: FCM_CREDENTIALS is not set", reason: "not_configured" },
  },
  phones: [{ app: "customer", platform: "ios", phones: 4, with_token: 1, without_token: 3 }],
  handover_failures: { last_hour: 0, last: null },
  outbox_waiting: 0,
  recent: [
    { notification_id: "n1", app: "customer", service: "fcm", platform: "ios", status: "failed", reason: "apple_key_missing", error: "apns_auth_error: (HTTP 401 THIRD_PARTY_AUTH_ERROR)", attempts: 1, at: "2026-12-13T09:00:00+00:00" },
  ],
};

describe("push health", () => {
  it("says in plain words what stops notifications, without any key", async () => {
    apiAnswers(() => ({ body: { data: report } }));
    view = await render(await PushHealthPage());

    const text = view.text();
    assert.match(text, /The push service has no Firebase key, so iPhone and Android notifications are not sent/);
    assert.match(text, /Apple refused Firebase for iPhone notifications/);
    assert.match(text, /1 of 4 phones have a working push token/);
    assert.match(text, /Apple key missing in Firebase: upload the \.p8 key/);
    assert.match(text, /Not set/);
    assert.ok(view.get('input[name="who"]'));
  });

  it("has English and French words for every problem and reason", () => {
    for (const p of words.PROBLEMS) {
      assert.ok(messages.en[words.problemKey(p)], p);
      assert.ok(messages.fr[words.problemKey(p)], p);
    }
    for (const r of words.REASONS) {
      assert.ok(messages.en[words.reasonKey(r)!], r);
      assert.ok(messages.fr[words.reasonKey(r)!], r);
    }
  });

  it("sends a test by phone number or email and refuses anything else", async () => {
    const bad = await actions.sendTestPush(null, form({ app: "driver", who: "Patrick" }));
    assert.equal(bad.ok, false);
    assert.equal(apiCalls.length, 0);

    apiAnswers(() => ({ status: 201, body: { data: { notification_id: "11111111-1111-1111-1111-111111111111", phones: 2, phones_without_token: 0, handed_over: true, error: null, reason: null, results: [] } } }));
    const good = await actions.sendTestPush(null, form({ app: "driver", who: "+243 81 000 0111" }));
    assert.equal(good.ok, true);
    assert.match(good.message, /2 phone/);
    const call = apiCalls.find((c) => c.path === "/admin/push-health/test");
    assert.deepEqual(call?.body, { app: "driver", phone: "+243810000111" });

    resetNext();
    cookieJar.set("tastylife_admin_session", { value: "tok-1" });
    apiAnswers(() => apiError(422, "validation_failed", "Invalid", { fields: { phone: ["This person has no phone signed in to this app."] } }));
    const none = await actions.sendTestPush(null, form({ app: "customer", who: "grace@example.com" }));
    assert.equal(none.ok, false);
  });
});

describe("ready-made campaigns", () => {
  it("shows them off until added, and adds one as a draft", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/marketing/templates")) {
        return {
          body: {
            data: [
              { key: "lunchtime", name: "Ready-made: daily lunchtime offer", type: "recurring", trigger: null, trigger_delay: null, recurrence: "daily", send_time: "11:30", time_zone: "Africa/Kinshasa", title_en: "Lunchtime!", body_en: "Hungry?", title_fr: "C’est l’heure du déjeuner !", body_fr: "Une petite faim ?", campaign: null },
              { key: "birthday", name: "Ready-made: birthday", type: "automated", trigger: "birthday", trigger_delay: null, recurrence: null, send_time: null, time_zone: null, title_en: "Happy birthday!", body_en: "Treat yourself.", title_fr: "Joyeux anniversaire !", body_fr: "Faites-vous plaisir.", campaign: { id: "c9", status: "draft" } },
            ],
          },
        };
      }
      if (call.path.startsWith("/admin/marketing/campaigns")) return { body: { data: [], meta: { page: 1, per_page: 50, total: 0 } } };
      return { body: { data: [] } };
    });
    view = await render(await MarketingPage());

    assert.match(view.text(), /Daily lunchtime offer/);
    assert.match(view.text(), /Every day at 11:30/);
    assert.match(view.text(), /Off/);
    assert.ok(view.get('a[href="/marketing/c9"]'));

    apiAnswers(() => ({ status: 201, body: { data: {} } }));
    const added = await actions.addCampaignTemplate(null, form({ template: "lunchtime" }));
    assert.equal(added.ok, true);
    const call = apiCalls.find((c) => c.path === "/admin/marketing/templates/lunchtime" && c.method === "POST");
    assert.ok(call);
    assert.ok(call.headers["Idempotency-Key"] ?? call.headers["idempotency-key"]);
  });
});
