/**
 * Render the ledger into docs/demo/end-to-end-proof.md.
 *
 * The document's job is to be unflattering where it should be. Each step says
 * how it was performed, and the summary counts them by mechanism, so a reader
 * can tell at a glance how much of "end to end" was somebody clicking a real
 * button and how much was the harness calling an endpoint.
 */

import { mkdir, writeFile } from "node:fs/promises";
import { dirname } from "node:path";

import { Ledger, MECHANISM } from "./steps.mjs";

const EXPLANATION = {
  [MECHANISM.tapped]:
    "Tapped on an iOS Simulator, in the shipped Customer app, by its integration test.",
  [MECHANISM.clicked]: "Clicked in Chrome, on the shipped portal's own page.",
  [MECHANISM.appCode]:
    "The shipped app's own code against the real API. Real app code and real HTTP, but no device and no screen.",
  [MECHANISM.backend]:
    "An API call made by the harness, because no shipped client performs this. Setup and verification only.",
};

const reference = process.argv[2] ?? "the customer's order";
const out = process.env.PROOF_OUT ?? "docs/demo/end-to-end-proof.md";

const ledger = new Ledger(process.env.LEDGER ?? "/tmp/tastylife-demo-steps.jsonl");
const entries = await ledger.entries();

if (entries.length === 0) {
  console.error("The ledger is empty. Nothing ran.");
  process.exit(1);
}

const counts = new Map();
for (const entry of entries) {
  counts.set(entry.mechanism, (counts.get(entry.mechanism) ?? 0) + 1);
}

const when = new Date(entries[0].at).toISOString().slice(0, 16).replace("T", " ");

const lines = [
  "# The demo, end to end",
  "",
  `One order — **${reference}** — from a tap on a phone to a paid delivery, with`,
  "every participant acting through its own interface.",
  "",
  `Recorded ${when} UTC by \`scripts/demo/end-to-end.sh\`. This file is generated;`,
  "re-running the script overwrites it.",
  "",
  "## What \"end to end\" means here",
  "",
  "Each step below says how it was performed, because that is the whole value of",
  "the document. A chain where the kitchen was a curl command proves very little.",
  "This one is:",
  "",
  "| How | Steps | What it means |",
  "| --- | --- | --- |",
];

for (const [mechanism, explanation] of Object.entries(EXPLANATION)) {
  const count = counts.get(mechanism) ?? 0;
  if (count === 0) continue;
  lines.push(`| **${mechanism}** | ${count} | ${explanation} |`);
}

lines.push(
  "",
  "The Customer app's own integration tests drive a kitchen, a dispatcher and a",
  "driver through raw API calls, which they label BACKEND CONTROL. In this run",
  "those three are the Owner portal, the Admin console and the Driver app",
  "instead — which is the point of running it this way.",
  "",
  "The steps marked **backend** are not part of the journey. They are the",
  "harness asking the API whether the click it just made actually changed",
  "anything, and a run where one of those disagreed would fail rather than",
  "appear here.",
  "",
  "## The chain",
  "",
);

entries.forEach((entry, index) => {
  lines.push(
    `### ${index + 1}. ${entry.actor} — ${entry.what}`,
    "",
    `*${entry.mechanism}*`,
    "",
    "```",
    String(entry.evidence ?? "").slice(0, 600),
    "```",
    "",
  );
});

lines.push(
  "## What this run does not show",
  "",
  "- **Payment.** Nothing here charges anybody. There is no payment provider in",
  "  this build and the totals are arithmetic, not money.",
  "- **Road routing.** Distances and ETAs come from H3 hexagon distance with a",
  "  detour factor. They are a placeholder, and wrong wherever the traffic is.",
  "- **Push notifications.** The apps poll a durable event feed. A real",
  "  deployment would need APNs and FCM.",
  "- **Background location.** The Driver app reports its position while it is in",
  "  the foreground. Neither platform keeps that running once the app is",
  "  suspended, and this build declares no background-location entitlement.",
  "- **The Driver app's screens.** The driver steps above are the app's own code",
  "  against the real API, not taps on a device. The taps are covered by the",
  "  Driver app's widget tests, which run against a fake backend.",
  "",
);

await mkdir(dirname(out), { recursive: true });
await writeFile(out, `${lines.join("\n")}\n`);

console.log(`${entries.length} steps written to ${out}`);
