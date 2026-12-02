/**
 * The ledger the end-to-end proof writes.
 *
 * Each step records who acted and *how*, because that distinction is the whole
 * value of the document. "The order reached the kitchen" is worth very little
 * if the kitchen was a curl command; it is worth a great deal if somebody
 * clicked a button in the shipped portal. Mixing the two and calling all of it
 * an end-to-end test is the specific dishonesty this format exists to prevent.
 */

import { appendFile, readFile } from "node:fs/promises";

/** How a step was performed. */
export const MECHANISM = {
  /** A tap on an iOS Simulator, in the shipped Customer app. */
  tapped: "tapped",
  /** A click in Chrome, on the shipped portal's own page. */
  clicked: "clicked",
  /**
   * The shipped app's own code against the real API, with no device.
   * Real app code, real HTTP - but nobody touched a screen.
   */
  appCode: "app code",
  /**
   * An API call made by the harness itself, because no shipped client does
   * this. Setup, and the demo-only endpoints.
   */
  backend: "backend",
};

export class Ledger {
  constructor(path) {
    this.path = path;
  }

  async record({ actor, mechanism, what, evidence }) {
    const entry = { actor, mechanism, what, evidence, at: new Date().toISOString() };
    await appendFile(this.path, `${JSON.stringify(entry)}\n`);
    console.log(`  [${mechanism}] ${actor}: ${what}`);
    return entry;
  }

  async entries() {
    const text = await readFile(this.path, "utf8").catch(() => "");

    return text
      .split("\n")
      .filter((line) => line.trim() !== "")
      .map((line) => JSON.parse(line));
  }
}
