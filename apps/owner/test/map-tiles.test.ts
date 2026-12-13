import assert from "node:assert/strict";
import { test } from "node:test";

import { mapTiles, positionProblem } from "../src/lib/map-tiles.ts";

test("a typed position says what is wrong with it (S13)", () => {
  assert.equal(positionProblem("", "15.3"), "missing");
  assert.equal(positionProblem("abc", "15.3"), "notNumber");
  assert.equal(positionProblem("-95", "15.3"), "latRange");
  assert.equal(positionProblem("-4.3", "200"), "lngRange");
  assert.equal(positionProblem("-4,3217", "15,3125"), null);
});

test("the map uses OpenStreetMap unless another https tile address is set", () => {
  delete process.env.OWNER_MAP_TILE_URL;
  assert.equal(mapTiles().tileUrl, "https://tile.openstreetmap.org/{z}/{x}/{y}.png");
  process.env.OWNER_MAP_TILE_URL = "http://insecure.example/{z}/{x}/{y}.png";
  assert.equal(mapTiles().tileUrl, "https://tile.openstreetmap.org/{z}/{x}/{y}.png");
  process.env.OWNER_MAP_TILE_URL = "https://tiles.example/{z}/{x}/{y}.png";
  assert.equal(mapTiles().tileUrl, "https://tiles.example/{z}/{x}/{y}.png");
  delete process.env.OWNER_MAP_TILE_URL;
});
