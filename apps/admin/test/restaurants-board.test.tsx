/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Restaurants as the portal redesign lists them (Dec 2026). */
type Page = (props: { searchParams: Promise<Record<string, string>> }) => Promise<React.ReactElement>;
let RestaurantsPage: Page;
before(async () => {
  RestaurantsPage = (await import("../src/app/(console)/restaurants/page.tsx")).default as unknown as Page;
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

describe("the restaurants list", () => {
  it("shows the way to going live, the views, and each restaurant's state, health and sales", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: ["admin.restaurant.manage"] } } } };
      return { body: { data: {
        pipeline: { applications: 6, documents: 3, menu: 4, ready: 2 },
        counts: { all: 412, open: 388, busy: 14, offline_rush: 2, paused: 8 },
        rows: [
          { id: "r-1", name: "Chez Mama Kin", zone: "Limete", branches: 1, status: "active", now: "offline_rush", busy_minutes: null, health: 81, rating: 4.5, sales_today_minor: 91850000, cancelled_percent: 2.9, currency: "CDF", phone: "+243810000000" },
          { id: "r-2", name: "Burger Bros", zone: "Gombe", branches: 2, status: "active", now: "busy", busy_minutes: 15, health: 92, rating: 4.6, sales_today_minor: 102230000, cancelled_percent: 1.1, currency: "CDF", phone: null },
        ],
        zones: [], cuisines: [], apply_url: "https://restaurant.example/apply",
      } } };
    });
    view = await render(await RestaurantsPage({ searchParams: Promise.resolve({ view: "busy", health: "nope" }) }));
    const text = view.text();

    const call = apiCalls.find((c) => c.path.startsWith("/admin/restaurants/board"))!;
    assert.match(call.path, /view=busy/);
    assert.doesNotMatch(call.path, /health=/, "an unknown health filter is ignored");
    assert.match(text, /New applications6/);
    assert.match(text, /Ready to go live2/);
    assert.match(text, /Offline in rush 2/);
    assert.match(text, /Offline in rush hour/);
    assert.match(text, /Busy · \+15 min/);
    assert.match(text, /918 500 FC/);
    assert.match(text, /2 branches/);
    assert.ok(view.get('a[href="/restaurants/r-1"]'));
  });
});
