import assert from "node:assert/strict";
import { test } from "node:test";

import { publicUrl } from "../src/lib/public-url.ts";

const h = (values: Record<string, string>) => ({ get: (name: string) => values[name] ?? null });

test("a sign-out goes back to the address the visitor used, not the server's own 0.0.0.0:3000", () => {
  assert.equal(publicUrl(h({ host: "0.0.0.0:3000", "x-forwarded-host": "admin.staging.example.com", "x-forwarded-proto": "https" }), "/login?session=denied", "https://0.0.0.0:3000"), "https://admin.staging.example.com/login?session=denied");
  assert.equal(publicUrl(h({ host: "partner.example.com" }), "/", "https://0.0.0.0:3000"), "https://partner.example.com/");
  assert.equal(publicUrl(h({ host: "localhost:3001", "x-forwarded-proto": "http" }), "/login", "http://localhost:3001"), "http://localhost:3001/login");
});

test("a host header that is not a plain host name is not followed", () => {
  assert.equal(publicUrl(h({ host: "evil.example.com/path@x" }), "/login", "https://portal.example.com"), "https://portal.example.com/login");
});
