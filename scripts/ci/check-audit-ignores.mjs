#!/usr/bin/env node
// Every security advisory we choose to ignore is written down with its
// reason, in the three places a scanner or a person reads it (security
// review, 13 Dec 2026):
//   - pnpm-workspace.yaml, auditConfig.ignoreGhsas: a comment line just above
//     each entry, saying what the advisory is;
//   - osv-scanner.toml: an [[IgnoredVulns]] entry with a reason and an end
//     date, so the pull-request dependency review agrees with `pnpm audit`;
//   - docs/ops/security-scanning.md, "Accepted risks".
// And osv-scanner.toml ignores nothing that pnpm does not.
//
//   node scripts/ci/check-audit-ignores.mjs     (no packages needed)
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = process.argv[2] ?? join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const read = (file) => readFileSync(join(root, file), 'utf8');

const workspace = read('pnpm-workspace.yaml').split('\n');
const osv = read('osv-scanner.toml');
const doc = read('docs/ops/security-scanning.md');

const problems = [];
const ignored = [];

let inList = false;
workspace.forEach((line, i) => {
  if (/^\s{2}ignoreGhsas:\s*$/.test(line)) {
    inList = true;
    return;
  }
  if (!inList) return;
  if (/^\S/.test(line)) {
    inList = false;
    return;
  }
  const entry = line.match(/^\s+-\s+(GHSA-[a-z0-9-]+)\s*$/);
  if (!entry) return;
  ignored.push(entry[1]);
  const above = (workspace[i - 1] ?? '').trim();
  if (!above.startsWith('#') || above.replace(/^#\s*/, '').length < 10) {
    problems.push(`pnpm-workspace.yaml: ${entry[1]} has no reason on the line above it`);
  }
});

const osvIds = [];
for (const block of osv.split(/^\[\[IgnoredVulns\]\]\s*$/m).slice(1)) {
  const id = block.match(/^id\s*=\s*"([^"]+)"/m)?.[1];
  if (!id) continue;
  osvIds.push(id);
  if (!/^reason\s*=\s*"[^"]{10,}"/m.test(block)) problems.push(`osv-scanner.toml: ${id} has no reason`);
  if (!/^ignoreUntil\s*=\s*\d{4}-\d{2}-\d{2}/m.test(block)) problems.push(`osv-scanner.toml: ${id} has no ignoreUntil date`);
}

for (const id of ignored) {
  if (!osvIds.includes(id)) problems.push(`${id} is ignored by pnpm but not in osv-scanner.toml`);
  if (!doc.includes(id)) problems.push(`${id} is ignored by pnpm but not listed in docs/ops/security-scanning.md`);
}
for (const id of osvIds) {
  if (!ignored.includes(id)) problems.push(`${id} is ignored in osv-scanner.toml but not by pnpm (pnpm-workspace.yaml)`);
}

if (problems.length) {
  for (const p of problems) console.error(`- ${p}`);
  process.exit(1);
}
console.log(`Ignored advisories: ${ignored.length}, each with its reason in pnpm-workspace.yaml, osv-scanner.toml and the doc.`);
