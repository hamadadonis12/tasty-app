#!/usr/bin/env node
/*
 * Fails when src/generated/api.ts is not what apps/api/api.json generates
 * (tracker NF-128).
 *
 * The API job already fails when api.json is stale; this closes the second
 * gap, between api.json and the types the portals compile against. Fix with:
 *
 *   pnpm --filter @tastylife/types generate
 */
import { execFileSync } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const pkg = path.resolve(here, "..");
const committed = path.join(pkg, "src/generated/api.ts");
const scratch = mkdtempSync(path.join(tmpdir(), "tastylife-types-"));
const fresh = path.join(scratch, "api.ts");

try {
  execFileSync(
    path.join(pkg, "node_modules/.bin/openapi-typescript"),
    [path.resolve(pkg, "../../apps/api/api.json"), "--output", fresh],
    { stdio: ["ignore", "ignore", "inherit"] },
  );

  if (readFileSync(fresh, "utf8") !== readFileSync(committed, "utf8")) {
    console.error(
      "packages/types/src/generated/api.ts is out of date with apps/api/api.json.\n" +
        "Run: pnpm --filter @tastylife/types generate",
    );
    process.exit(1);
  }

  console.log("Generated API types match apps/api/api.json.");
} finally {
  rmSync(scratch, { recursive: true, force: true });
}
