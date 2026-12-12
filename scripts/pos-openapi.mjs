#!/usr/bin/env node
/*
 * The POS integration's own OpenAPI document (docs/integrations/pos-openapi.json),
 * cut from the full one (apps/api/api.json, made by `artisan scramble:export`):
 * the operations tagged "POS integration", the schemas they use, and the
 * partner-key security scheme. Publish it to POS companies as is.
 *
 *   node scripts/pos-openapi.mjs
 */
import { readFileSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const full = JSON.parse(readFileSync(join(root, "apps/api/api.json"), "utf8"));
const TAG = "POS integration";

const paths = {};
for (const [path, item] of Object.entries(full.paths)) {
  const kept = {};
  for (const [method, op] of Object.entries(item)) {
    if (op && typeof op === "object" && Array.isArray(op.tags) && op.tags.includes(TAG)) {
      kept[method] = { ...op, security: [{ partnerKey: [] }] };
    }
  }
  if (Object.keys(kept).length > 0) paths[path] = kept;
}

// Every component the kept operations reach, and what those reach.
const components = {};
const pending = [JSON.stringify(paths)];
while (pending.length > 0) {
  for (const [, section, name] of pending.pop().matchAll(/"#\/components\/([A-Za-z]+)\/([^"]+)"/g)) {
    components[section] ??= {};
    if (components[section][name] !== undefined) continue;
    const found = full.components?.[section]?.[name];
    if (found === undefined) continue;
    components[section][name] = found;
    pending.push(JSON.stringify(found));
  }
}

components.securitySchemes = {
  partnerKey: {
    type: "http",
    scheme: "bearer",
    description: "A TastyLife partner API key (tlp_...), sent as `Authorization: Bearer tlp_...` or `X-Api-Key: tlp_...`. See docs/integrations/pos-api.md.",
  },
};

const document = {
  openapi: full.openapi,
  info: {
    title: "TastyLife POS integration API",
    version: "1.0.0",
    description: readFileSync(join(root, "docs/integrations/pos-openapi-intro.md"), "utf8"),
  },
  servers: [
    { url: "https://api.tastylife.cd/api/v1", description: "Production (and sandbox locations: the environment comes with the location)" },
    { url: "http://localhost:8000/api/v1", description: "A developer machine" },
  ],
  security: [{ partnerKey: [] }],
  tags: (full.tags ?? []).filter((t) => t.name === TAG),
  paths,
  components,
};

writeFileSync(join(root, "docs/integrations/pos-openapi.json"), `${JSON.stringify(document, null, 4)}\n`);
console.log(`docs/integrations/pos-openapi.json: ${Object.keys(paths).length} paths`);
