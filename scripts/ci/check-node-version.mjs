#!/usr/bin/env node
/*
 * One Node version for the portals, everywhere (tracker NF-073).
 *
 * CI tested the portals on Node 22 while the production image ran Node 24, so
 * a green build said nothing about the runtime that serves restaurants and
 * operations. The version is written once, in .nvmrc; this script fails if the
 * portal Dockerfile or any package's "engines" disagrees with it, and, on CI,
 * if the job itself runs another version.
 *
 *   node scripts/ci/check-node-version.mjs
 */
import { readFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
const read = (file) => readFileSync(path.join(root, file), "utf8");

const wanted = read(".nvmrc").trim();
const problems = [];

if (!/^\d+$/.test(wanted)) problems.push(`.nvmrc should hold a major version only, found "${wanted}"`);

const range = `>=${wanted} <${Number(wanted) + 1}`;

for (const file of ["deploy/portal.Dockerfile", "deploy/push.Dockerfile"]) {
  const dockerfile = read(file).match(/^ARG NODE_VERSION=(\S+)/m)?.[1];
  if (dockerfile !== wanted) {
    problems.push(`${file} builds on Node ${dockerfile ?? "(none)"}, .nvmrc says ${wanted}`);
  }
}

for (const file of ["package.json", "apps/owner/package.json", "apps/admin/package.json", "packages/types/package.json", "apps/push-notifications/package.json"]) {
  const engines = JSON.parse(read(file)).engines?.node;
  if (engines !== range) problems.push(`${file} engines.node is "${engines ?? "(none)"}", expected "${range}"`);
}

const running = process.versions.node.split(".")[0];
if (process.env.CI && running !== wanted) problems.push(`this CI job runs Node ${running}, .nvmrc says ${wanted}`);

if (problems.length > 0) {
  console.error(`Node versions disagree:\n${problems.map((p) => `- ${p}`).join("\n")}`);
  process.exit(1);
}

console.log(`Node ${wanted} everywhere.`);
