import assert from "node:assert/strict";
import { test } from "node:test";

import { bearing, colourOf, driversIn, nextStop, tabOf } from "../src/lib/live.ts";
import type { LiveDelivery, LiveDriver, LiveSnapshot } from "../src/lib/types.ts";

const driver = (over: Partial<LiveDriver>): LiveDriver => ({
  driver_id: "d",
  name: "Driver",
  status: "free",
  vehicle_type: "moto",
  plate: null,
  idle_minutes: 0,
  delivery_id: null,
  step: 0,
  location: { lat: -4.3, lng: 15.3, age_seconds: 5, is_fresh: true },
  ...over,
});

const delivery = (over: Partial<LiveDelivery>): LiveDelivery => ({
  delivery_id: "x",
  order_reference: "TL-1",
  stage: "toCustomer",
  step: 3,
  restaurant: "Burger Lab",
  pickup: { name: "Gombe", lat: "-4.31", lng: "15.30" },
  dropoff: { area: "Barumbu", lat: -4.32, lng: 15.32 },
  eta_at: null,
  eta_minutes: 6,
  late: false,
  minutes_late: 0,
  cash_to_collect_minor: 0,
  currency: "CDF",
  can_release: false,
  driver: { id: "d", name: "Driver" },
  ...over,
});

test("drivers fall into the four lists", () => {
  assert.equal(tabOf(driver({ status: "delivering" })), "road");
  assert.equal(tabOf(driver({ status: "idle" })), "idle");
  assert.equal(tabOf(driver({ status: "paused" })), "off");
});

test("a late delivery is drawn in tomato, whatever else", () => {
  assert.equal(colourOf(driver({ status: "delivering" }), delivery({ late: true })), "#F2545B");
  assert.equal(colourOf(driver({ status: "free" }), undefined), "#4CC9A0");
});

test("the latest driver comes first, and search finds an order reference", () => {
  const snapshot = {
    drivers: [
      driver({ driver_id: "a", name: "Ama", status: "delivering", delivery_id: "1" }),
      driver({ driver_id: "b", name: "Ben", status: "delivering", delivery_id: "2" }),
    ],
    deliveries: [
      delivery({ delivery_id: "1", order_reference: "TL-11" }),
      delivery({ delivery_id: "2", order_reference: "TL-22", late: true, minutes_late: 9 }),
    ],
  } as unknown as LiveSnapshot;

  assert.deepEqual(
    driversIn(snapshot, "road", "").map((d) => d.driver_id),
    ["b", "a"],
  );
  assert.deepEqual(
    driversIn(snapshot, "road", "tl-11").map((d) => d.driver_id),
    ["a"],
  );
});

test("the next stop is the restaurant before pickup, the customer after", () => {
  assert.deepEqual(nextStop(delivery({ step: 1 })), { lat: -4.31, lng: 15.3 });
  assert.deepEqual(nextStop(delivery({ step: 3 })), { lat: -4.32, lng: 15.32 });
});

test("bearings point the arrow the right way", () => {
  assert.equal(Math.round(bearing({ lat: 0, lng: 0 }, { lat: 1, lng: 0 })), 0);
  assert.equal(Math.round(bearing({ lat: 0, lng: 0 }, { lat: 0, lng: 1 })), 90);
});
