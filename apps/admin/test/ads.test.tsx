/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * Promoted banners and restaurant cover photos in the console (owner request,
 * like HungerStation): what each action sends, what it refuses before
 * sending, and what the pages show.
 */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let actions: typeof import("../src/lib/ad-actions.ts");
let AdsPage: Page<{ searchParams: Promise<{ page?: string }> }>;
let RestaurantPage: Page<{ params: Promise<{ restaurant: string }> }>;

before(async () => {
  actions = await import("../src/lib/ad-actions.ts");
  AdsPage = (await import("../src/app/(console)/ads/page.tsx")).default as unknown as typeof AdsPage;
  RestaurantPage = (await import("../src/app/(console)/restaurants/[restaurant]/page.tsx")).default as unknown as typeof RestaurantPage;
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

const RESTAURANT = "11111111-1111-4111-8111-111111111111";
const BANNER = "22222222-2222-4222-8222-222222222222";
const CITY = "33333333-3333-4333-8333-333333333333";

function form(fields: Record<string, string | string[] | Blob>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) {
    if (value instanceof Blob) data.set(key, value);
    else for (const one of Array.isArray(value) ? value : [value]) data.append(key, one);
  }
  return data;
}

const jpeg = (bytes = 1000) => new File([new Uint8Array(bytes)], "banner.jpg", { type: "image/jpeg" });
const last = () => apiCalls[apiCalls.length - 1];
const sent = () => last()?.body as FormData;

const BANNER_FIELDS = {
  title: "Burger week at Burger Lab",
  placement: "home_carousel",
  target_type: "restaurant",
  target_restaurant_id: RESTAURANT,
  starts_at: "2026-12-01T10:00",
  ends_at: "2026-12-31T22:00",
  position: "2",
  city_ids: [CITY],
  active: "on",
};

const BANNER_ROW = {
  id: BANNER,
  title: "Burger week at Burger Lab",
  placement: "home_carousel",
  placement_label: "Home carousel",
  image_url: "https://cdn.example/banner-1200.jpg",
  image_sizes: [],
  target: { type: "restaurant", label: "Restaurant", restaurant_id: RESTAURANT, restaurant_name: "Burger Lab", item_id: null, item_name: null, cuisine: null, promo_code: null, app_path: null },
  cities: [{ id: CITY, name: "Kinshasa" }],
  zones: [],
  starts_at: "2026-12-01T09:00:00+00:00",
  ends_at: null,
  position: 2,
  active: true,
  running: true,
  stats: { impressions: 1200, taps: 30, tap_rate_percent: 2.5 },
  created_at: null,
  updated_at: null,
};

describe("promoted banners", () => {
  it("creates a banner as a form with its picture, Kinshasa times and a key against double clicks", async () => {
    apiAnswers(() => ({ status: 201, body: { data: BANNER_ROW } }));

    const result = await actions.createBanner(null, form({ ...BANNER_FIELDS, image: jpeg() }));

    assert.equal(result.ok, true, result.message);
    assert.equal(last()?.method, "POST");
    assert.equal(last()?.path, "/admin/ads");
    assert.ok(sent() instanceof FormData);
    assert.equal(sent().get("title"), "Burger week at Burger Lab");
    // 10:00 in Kinshasa is 09:00 UTC.
    assert.equal(sent().get("starts_at"), "2026-12-01T09:00:00.000Z");
    assert.deepEqual(sent().getAll("city_ids[]"), [CITY]);
    assert.equal(sent().get("active"), "1");
    assert.ok(sent().get("image") instanceof Blob);
    // The browser sets the form's own content type; JSON must not be claimed.
    assert.equal(last()?.headers["Content-Type"] ?? last()?.headers["content-type"], undefined);
    assert.ok(last()?.headers["Idempotency-Key"] || last()?.headers["idempotency-key"]);
    assert.ok(revalidated.includes("/ads"));
  });

  it("refuses before sending: no picture for the carousel, a wrong file, a dish row in Picked for you, bad dates", async () => {
    assert.match((await actions.createBanner(null, form(BANNER_FIELDS))).message, /needs a picture/);
    assert.match(
      (await actions.createBanner(null, form({ ...BANNER_FIELDS, image: new File(["x"], "a.gif", { type: "image/gif" }) }))).message,
      /JPEG, PNG or WebP/,
    );
    assert.match((await actions.createBanner(null, form({ ...BANNER_FIELDS, image: jpeg(6 * 1024 * 1024) }))).message, /over 5 MB/);
    assert.match(
      (await actions.createBanner(null, form({ ...BANNER_FIELDS, placement: "picked_for_you", target_type: "cuisine", target_cuisine: "congolese" }))).message,
      /choose a restaurant/,
    );
    assert.match((await actions.createBanner(null, form({ ...BANNER_FIELDS, ends_at: "2026-11-30T10:00", image: jpeg() }))).message, /Check the dates/);
    assert.match((await actions.createBanner(null, form({ ...BANNER_FIELDS, target_type: "dish", image: jpeg() }))).message, /Choose the dish/);
    assert.equal(apiCalls.length, 0);
  });

  it("sends only the target field that goes with the chosen type", async () => {
    apiAnswers(() => ({ status: 201, body: { data: BANNER_ROW } }));

    await actions.createBanner(null, form({ ...BANNER_FIELDS, target_type: "promo_code", target_promo_code: "BURGER10", target_cuisine: "congolese", image: jpeg() }));

    assert.equal(sent().get("target_promo_code"), "BURGER10");
    assert.equal(sent().get("target_cuisine"), null);
    assert.equal(sent().get("target_restaurant_id"), null);
  });

  it("an edit leaves untouched times alone and clears a removed end", async () => {
    apiAnswers(() => ({ body: { data: BANNER_ROW } }));

    await actions.updateBanner(
      null,
      form({ ...BANNER_FIELDS, id: BANNER, starts_at: "2026-12-01T10:00", original_starts_at: "2026-12-01T09:00:45+00:00", ends_at: "", original_ends_at: "2026-12-31T21:00:00+00:00" }),
    );

    const body = last()?.body as Record<string, unknown>;
    assert.equal(last()?.method, "PATCH");
    assert.equal(last()?.path, `/admin/ads/${BANNER}`);
    assert.equal("starts_at" in body, false);
    assert.equal(body.ends_at, null);
    assert.deepEqual(body.city_ids, [CITY]);
    assert.ok(revalidated.includes(`/ads/${BANNER}`));
  });

  it("shows the API's reason when it refuses", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { image: ["The picture must be at least 800 pixels wide."] }));

    const result = await actions.createBanner(null, form({ ...BANNER_FIELDS, image: jpeg() }));

    assert.deepEqual(result, { ok: false, message: "The picture must be at least 800 pixels wide." });
  });

  it("pauses a banner", async () => {
    apiAnswers(() => ({ body: { data: { ...BANNER_ROW, active: false } } }));

    const result = await actions.setBannerActive(null, form({ id: BANNER, active: "0" }));

    assert.deepEqual(last()?.body, { active: false });
    assert.match(result.message, /paused/);
  });

  it("lists banners with where they show and how often they were seen and tapped", async () => {
    apiAnswers(() => ({
      body: {
        data: [BANNER_ROW],
        meta: {
          page: 1,
          per_page: 50,
          total: 1,
          placements: [{ value: "home_carousel", label: "Home carousel" }, { value: "picked_for_you", label: "Picked for you" }],
          target_types: [{ value: "restaurant", label: "Restaurant" }],
          app_paths: ["/rewards"],
          image: { ratio: 2, min_width: 800, min_height: 400, widths: [1200, 600] },
          cities: [{ id: CITY, name: "Kinshasa", zones: [{ id: "z-1", name: "Gombe" }] }],
          cuisines: [{ code: "congolese", name: "Congolese" }],
          restaurants: [{ id: RESTAURANT, name: "Burger Lab" }],
        },
      },
    }));

    view = await render(await AdsPage({ searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /Burger week at Burger Lab/);
    assert.match(view.text(), /Seen 1200 · tapped 30/);
    assert.match(view.text(), /2.5 % of views tapped/);
    assert.match(view.text(), /Showing/);
    assert.match(view.text(), /Gombe/);
    assert.match(view.text(), /read aloud to people who use a screen reader/);
  });
});

describe("restaurant cover photo and logo", () => {
  it("uploads a cover to the restaurant and refuses a wrong file before sending", async () => {
    apiAnswers(() => ({ body: { data: {} } }));

    assert.match((await actions.uploadRestaurantPicture(null, form({ restaurant: RESTAURANT, kind: "cover" }))).message, /Choose a picture/);
    assert.match(
      (await actions.uploadRestaurantPicture(null, form({ restaurant: RESTAURANT, kind: "cover", image: new File(["x"], "a.heic", { type: "image/heic" }) }))).message,
      /JPEG, PNG or WebP/,
    );
    assert.equal(apiCalls.length, 0);

    const result = await actions.uploadRestaurantPicture(null, form({ restaurant: RESTAURANT, kind: "cover", image: jpeg() }));
    assert.equal(result.ok, true);
    assert.equal(last()?.path, `/admin/restaurants/${RESTAURANT}/images/cover`);
    assert.ok(sent().get("image") instanceof Blob);
    assert.ok(revalidated.includes(`/restaurants/${RESTAURANT}`));

    await actions.removeRestaurantPicture(null, form({ restaurant: RESTAURANT, kind: "logo" }));
    assert.equal(last()?.method, "DELETE");
    assert.equal(last()?.path, `/admin/restaurants/${RESTAURANT}/images/logo`);
  });

  it("the restaurant page shows the cover with the logo on it, or says the app uses a food photo", async () => {
    const limits = { cover: { ratio: 1.78, min_width: 960, min_height: 540, widths: [1200, 600] }, logo: { ratio: 1, min_width: 256, min_height: 256, widths: [512, 128] }, max_kilobytes: 5120 };
    const pictures = { id: RESTAURANT, cover_url: null, cover_sizes: [], logo_url: "https://cdn.example/logo.jpg", logo_sizes: [], branches: [], limits };
    apiAnswers((call) => ({
      body: {
        data: call.path.endsWith("/images")
          ? pictures
          : { id: RESTAURANT, name: "Burger Lab", slug: "burger-lab", status: "active", status_reason: null, is_orderable: true, branch_count: 1, branches: [], members: [] },
      },
    }));

    view = await render(await RestaurantPage({ params: Promise.resolve({ restaurant: RESTAURANT }) }));

    assert.match(view.text(), /Cover photo and logo/);
    assert.match(view.text(), /No cover photo: the app shows a food photo/);
    assert.match(view.text(), /at least 960×540 px/);
    assert.equal(view.get("img[alt='Logo']").getAttribute("src"), "https://cdn.example/logo.jpg");
  });
});
