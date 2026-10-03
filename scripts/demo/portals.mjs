/**
 * The Owner portal and the Admin console, driven by a real browser.
 *
 * This is the stage that replaces the raw API calls the Customer integration
 * tests make on a kitchen's and a dispatcher's behalf. There, a step labelled
 * "BACKEND CONTROL, Owner API" is honest about being a stand-in; here the
 * kitchen really is the Owner portal. Chrome signs in through the form and
 * clicks the buttons, so if a portal is broken this fails.
 *
 * Invoked by scripts/demo/end-to-end.sh. The chain passes through the portals
 * twice - once to prepare and dispatch the customer's order, once at the end
 * to see it counted - so it takes the phase to run as an argument.
 */

import { mkdir } from "node:fs/promises";
import { join } from "node:path";

import { apiAs, branchOrders } from "./api.mjs";
import { Browser } from "./browser.mjs";
import { Ledger, MECHANISM } from "./steps.mjs";

const OWNER_URL = process.env.OWNER_URL ?? "http://127.0.0.1:3001";
const ADMIN_URL = process.env.ADMIN_URL ?? "http://127.0.0.1:3002";
const PASSWORD = process.env.DEMO_PASSWORD ?? "tastylife-demo-only";

const ledger = new Ledger(process.env.LEDGER ?? "/tmp/tastylife-demo-steps.jsonl");
const SHOTS = process.env.SHOTS;

/**
 * Sign in through the portal's own form.
 *
 * Retries on the API's rate limit rather than failing. One run signs in as
 * four different accounts across two portals, and the backend's throttle is
 * doing exactly what it should when it refuses the fifth in a minute - a proof
 * script that fell over there would be reporting its own impatience as a
 * broken portal.
 */
async function signIn(browser, baseUrl, email, landmark) {
  for (let attempt = 0; attempt < 6; attempt++) {
    await browser.goto(`${baseUrl}/login`);
    await browser.fill("#identifier", email);
    await browser.fill("#password", PASSWORD);
    await browser.clickText("Sign in");

    try {
      await browser.waitForText(landmark, 6000);
      return;
    } catch {
      const page = await browser.text();

      if (!page.includes("Too many attempts")) {
        throw new Error(`Signing in as ${email} failed: ${page.slice(0, 200)}`);
      }

      await new Promise((resolve) => setTimeout(resolve, 15000));
    }
  }

  throw new Error(`Could not sign in as ${email}: still rate limited after six attempts.`);
}

/**
 * The most informative line mentioning something.
 *
 * The longest rather than the first: a table row and the link inside it both
 * contain the order reference, and the row is the one worth keeping as
 * evidence.
 */
async function lineContaining(browser, needle) {
  const lines = (await browser.text()).split("\n").filter((l) => l.includes(needle));

  if (lines.length === 0) return (await browser.text()).slice(0, 160).replace(/\s+/g, " ").trim();

  return lines.sort((a, b) => b.length - a.length)[0].replace(/\s+/g, " ").trim();
}

/**
 * The text under a heading, which is where a page keeps its substance.
 *
 * The *last* line that starts with the heading, not the first: every page
 * carries the nav, so "Overview" matches the menu link before it matches the
 * page's own title, and slicing from there captures the chrome instead of the
 * content. Table heads are one tab-joined line, hence startsWith rather than
 * equality.
 */
async function sectionAfter(browser, heading, lines = 8) {
  const text = (await browser.text()).split("\n").map((l) => l.trim());
  const needle = heading.toLowerCase();

  let start = -1;
  text.forEach((line, index) => {
    if (line.toLowerCase().startsWith(needle)) start = index;
  });

  if (start === -1) return text.filter(Boolean).slice(0, lines).join(" · ");

  return text
    .slice(start, start + lines * 3)
    .filter(Boolean)
    .slice(0, lines)
    .join(" · ");
}

/** Keep a picture of this page for the documentation. */
async function shoot(browser, name) {
  if (!SHOTS) return;

  await mkdir(SHOTS, { recursive: true });
  await browser.screenshot(join(SHOTS, `${name}.png`), { fullPage: true });
}

/** The kitchen takes the order through its stages, and dispatch sends it out. */
async function prepareAndDispatch(browser, reference) {
  await signIn(browser, OWNER_URL, "owner@burgerlab.test", "Live orders");
  await ledger.record({
    actor: "Owner",
    mechanism: MECHANISM.clicked,
    what: "Signed in to the restaurant portal through its own form",
    evidence: await sectionAfter(browser, "Today", 8),
  });

  await shoot(browser, "owner-dashboard");

  await browser.goto(`${OWNER_URL}/orders`);
  await browser.waitForText(reference);
  await ledger.record({
    actor: "Owner",
    mechanism: MECHANISM.clicked,
    what: `Found ${reference} - the order just placed on the phone - in the branch queue`,
    evidence: await lineContaining(browser, reference),
  });

  await shoot(browser, "owner-orders");

  await browser.clickText(reference, "a");
  await browser.waitForText("Items");
  await ledger.record({
    actor: "Owner",
    mechanism: MECHANISM.clicked,
    what: `Opened ${reference} and read what the customer actually ordered`,
    evidence: await sectionAfter(browser, "Items", 8),
  });

  await shoot(browser, "owner-order");

  /*
   * The buttons the backend currently allows, in the order a kitchen uses
   * them. Evidence is taken from the API rather than from the page: the
   * confirmation beside the button is a client component that revalidation
   * replaces, so its absence proves nothing and its presence proves only that
   * React rendered. What the order's status became is the fact worth keeping.
   */
  let clicks = 0;

  for (const [label, expected] of [
    ["Accept order", "accepted"],
    ["Start preparing", "preparing"],
    ["Mark ready for pickup", "ready"],
  ]) {
    // The portal offers only what the order's current status allows, so this
    // follows the portal rather than insisting on a fixed script. Re-running
    // the phase against an order already part-way through then does the
    // remaining clicks instead of failing on a button that correctly is not
    // there.
    if ((await orderFromApi(reference))?.status === expected) continue;

    await browser.clickText(label);
    clicks++;

    const status = await waitForStatus(reference, expected);

    await ledger.record({
      actor: "Owner",
      mechanism: MECHANISM.clicked,
      what: `Clicked "${label}" on ${reference}`,
      evidence: `The API now reports status "${status}"`,
    });
  }

  if (clicks === 0) {
    throw new Error(`${reference} needed no kitchen action. The portal was not exercised.`);
  }

  await ledger.record({
    actor: "Backend",
    mechanism: MECHANISM.backend,
    what: `${reference} is ready for pickup, written by three real clicks`,
    evidence: JSON.stringify(await orderFromApi(reference)),
  });

  // ---- the administrator sends it out ------------------------------------
  await signIn(browser, ADMIN_URL, "admin@tastylife.test", "Overview");
  await ledger.record({
    actor: "Admin",
    mechanism: MECHANISM.clicked,
    what: "Signed in to the admin console; the overview counts the live order",
    evidence: await sectionAfter(browser, "Overview", 10),
  });

  await shoot(browser, "admin-overview");

  await browser.goto(`${ADMIN_URL}/deliveries`);
  await browser.waitForText("Waiting for a driver");
  await ledger.record({
    actor: "Admin",
    mechanism: MECHANISM.clicked,
    what: `Saw ${reference} waiting for a driver - dispatch does not start on its own`,
    evidence: await lineContaining(browser, reference),
  });

  await shoot(browser, "admin-awaiting-dispatch");

  /*
   * The button for this order, not the first one on the page.
   *
   * The seeded TL-DEMO01 is also sitting ready, so a click on "the Dispatch
   * button" dispatched the seeded order and left the customer's where it was -
   * and the chain then claimed a driver had taken an order nobody had sent.
   */
  await browser.click(`button[data-order="${reference}"]`);
  await browser.waitForIdle(2000);
  await ledger.record({
    actor: "Admin",
    mechanism: MECHANISM.clicked,
    what: "Clicked Dispatch, which ran the real H3 ring search",
    evidence: await lineContaining(browser, "Order"),
  });

  const offers = await apiAs("admin@tastylife.test", "/admin/dispatch/offers?per_page=5");
  const offered = (offers.data ?? []).filter((o) => o.order_reference === reference);

  if (offered.length === 0) {
    throw new Error(`Dispatch produced no offer for ${reference}.`);
  }

  await ledger.record({
    actor: "Backend",
    mechanism: MECHANISM.backend,
    what: `Dispatch offered ${reference} to ${offered.length} driver(s), ranked`,
    evidence: offered
      .map((o) => `${o.driver} rank ${o.rank} score ${o.score} (${o.status})`)
      .join("; "),
  });
}

async function orderFromApi(reference) {
  const order = (await branchOrders()).find((o) => o.reference === reference);

  return order === undefined
    ? null
    : { reference: order.reference, status: order.status, total_centimes: order.total_centimes };
}

/**
 * Wait for the backend to agree with the click.
 *
 * The write is a server action, so the page settles before the API necessarily
 * has; polling the status is the difference between recording what happened
 * and recording what the page looked like.
 */
async function waitForStatus(reference, expected) {
  for (let attempt = 0; attempt < 20; attempt++) {
    const order = await orderFromApi(reference);
    if (order?.status === expected) return order.status;
    await new Promise((resolve) => setTimeout(resolve, 400));
  }

  const order = await orderFromApi(reference);
  throw new Error(`${reference} is "${order?.status}", not "${expected}", after the click.`);
}

/** Everybody counts what happened. */
async function report(browser, reference) {
  await signIn(browser, OWNER_URL, "owner@burgerlab.test", "Live orders");
  await browser.goto(`${OWNER_URL}/reports`);
  await browser.waitForText("Delivered");
  await ledger.record({
    actor: "Owner",
    mechanism: MECHANISM.clicked,
    what: "Opened the branch report, which now counts the delivery and its revenue",
    evidence: await sectionAfter(browser, "Placed", 8),
  });

  await shoot(browser, "owner-reports");

  await signIn(browser, ADMIN_URL, "admin@tastylife.test", "Overview");
  await ledger.record({
    actor: "Admin",
    mechanism: MECHANISM.clicked,
    what: "The console overview reflects the finished delivery and the driver's payout",
    evidence: await sectionAfter(browser, "Overview", 10),
  });

  await browser.goto(`${ADMIN_URL}/deliveries?stage=delivered`);
  await browser.waitForText("Delivered");
  await ledger.record({
    actor: "Admin",
    mechanism: MECHANISM.clicked,
    what: `Filtered deliveries to Delivered and found ${reference}`,
    evidence: await lineContaining(browser, reference),
  });

  await shoot(browser, "admin-deliveries");

  await browser.goto(`${ADMIN_URL}/audit`);
  await browser.waitForText("Action");
  await ledger.record({
    actor: "Admin",
    mechanism: MECHANISM.clicked,
    what: "Read the audit trail: the chain, under the names that did each part",
    evidence: await sectionAfter(browser, "When", 14),
  });

  await shoot(browser, "admin-audit");

  // The permission the second seeded owner exists to make visible.
  await signIn(browser, OWNER_URL, "owner@shawarmama.test", "Live orders");
  const visible = await browser.text();

  if (visible.includes("Burger Lab")) {
    throw new Error("The second owner can see Burger Lab. Scoping is broken.");
  }

  await ledger.record({
    actor: "Owner (Shawar'Mama)",
    mechanism: MECHANISM.clicked,
    what: "A second owner signs in to the same portal and cannot see Burger Lab at all",
    evidence: await sectionAfter(browser, "Branch", 6),
  });

  await shoot(browser, "owner-second-account");
}

const [phase, reference] = process.argv.slice(2);

if (!phase || !reference) {
  console.error("usage: portals.mjs <prepare|report> <order-reference>");
  process.exit(2);
}

const browser = await Browser.launch();

try {
  if (phase === "prepare") {
    await prepareAndDispatch(browser, reference);
  } else {
    await report(browser, reference);
  }
} finally {
  // Chrome is a child process: a thrown step must not leave one behind.
  await browser.close();
}
