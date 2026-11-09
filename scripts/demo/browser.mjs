/**
 * A very small Chrome driver, over the DevTools protocol.
 *
 * Why this exists rather than Playwright: the portal screenshots in
 * `docs/demo/` have to come from the real pages, driven the way a person would
 * drive them - typing into the login form, clicking the buttons - or they
 * prove nothing about whether the portals work. That needs a real browser, and
 * this repo should not grow a hundred-megabyte test dependency to take eight
 * pictures. Node 22+ has a WebSocket client built in, and Chrome is already on
 * the machine, so the whole driver is this file.
 *
 * It is deliberately minimal: navigate, type, click, read text, screenshot.
 * Anything more and the right answer becomes a real browser-automation
 * library.
 */

import { spawn } from "node:child_process";
import { mkdtemp, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";

const CHROME =
  process.env.CHROME_PATH ??
  "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome";

export class Browser {
  #process;
  #socket;
  #nextId = 1;
  #pending = new Map();
  #sessionId;

  /**
   * `lang` sets the browser's Accept-Language, so a page that follows the
   * browser's language can be driven in French or English on purpose.
   */
  static async launch({ width = 1440, height = 900, lang = "en-GB" } = {}) {
    const browser = new Browser();
    await browser.#start(width, height, lang);
    return browser;
  }

  async #start(width, height, lang) {
    const profile = await mkdtemp(join(tmpdir(), "tastylife-shots-"));

    this.#process = spawn(
      CHROME,
      [
        "--headless=new",
        "--remote-debugging-port=0",
        `--user-data-dir=${profile}`,
        `--window-size=${width},${height}`,
        `--lang=${lang}`,
        `--accept-lang=${lang}`,
        "--no-first-run",
        "--no-default-browser-check",
        "--disable-gpu",
        "--hide-scrollbars",
        "about:blank",
      ],
      { stdio: ["ignore", "ignore", "pipe"] },
    );

    // Chrome prints the port it chose on stderr. Asking for port 0 and reading
    // it back means two runs cannot collide on a fixed port.
    const endpoint = await new Promise((resolve, reject) => {
      let buffer = "";
      const timer = setTimeout(
        () => reject(new Error("Chrome did not report a debugging port.")),
        20000,
      );

      this.#process.stderr.on("data", (chunk) => {
        buffer += String(chunk);
        const match = buffer.match(/ws:\/\/[^\s]+/);
        if (match) {
          clearTimeout(timer);
          resolve(match[0]);
        }
      });

      this.#process.on("exit", (code) => {
        clearTimeout(timer);
        reject(new Error(`Chrome exited with ${code}.`));
      });
    });

    this.#socket = new WebSocket(endpoint);

    await new Promise((resolve, reject) => {
      this.#socket.onopen = resolve;
      this.#socket.onerror = () => reject(new Error("Could not connect to Chrome."));
    });

    this.#socket.onmessage = (event) => this.#receive(JSON.parse(event.data));

    const { targetId } = await this.#send("Target.createTarget", { url: "about:blank" });
    const attached = await this.#send("Target.attachToTarget", { targetId, flatten: true });
    this.#sessionId = attached.sessionId;

    await this.#send("Page.enable");
    await this.#send("Runtime.enable");
    await this.#send("Network.enable");
  }

  #receive(message) {
    if (message.id === undefined) return;

    const waiting = this.#pending.get(message.id);
    if (!waiting) return;

    this.#pending.delete(message.id);

    if (message.error) {
      waiting.reject(new Error(`${message.method ?? "CDP"}: ${message.error.message}`));
      return;
    }

    waiting.resolve(message.result);
  }

  #send(method, params = {}) {
    const id = this.#nextId++;

    const payload = { id, method, params };
    if (this.#sessionId && !method.startsWith("Target.")) payload.sessionId = this.#sessionId;

    this.#socket.send(JSON.stringify(payload));

    return new Promise((resolve, reject) => {
      this.#pending.set(id, { resolve, reject });
      setTimeout(() => {
        if (this.#pending.delete(id)) reject(new Error(`${method} timed out.`));
      }, 30000);
    });
  }

  /** Run an expression in the page and return its value. */
  async evaluate(expression) {
    const result = await this.#send("Runtime.evaluate", {
      expression,
      awaitPromise: true,
      returnByValue: true,
    });

    if (result.exceptionDetails) {
      throw new Error(result.exceptionDetails.exception?.description ?? "Page threw.");
    }

    return result.result.value;
  }

  async goto(url) {
    await this.#send("Page.navigate", { url });
    await this.waitForIdle();
  }

  /**
   * Wait for the document to finish and the page to stop changing.
   *
   * Polling `readyState` plus a short settle is crude, but these pages are
   * server-rendered: by the time the document is complete the content is
   * already there, and the settle covers the hydration that follows.
   */
  async waitForIdle(settleMs = 350) {
    const deadline = Date.now() + 15000;

    while (Date.now() < deadline) {
      const state = await this.evaluate("document.readyState");
      if (state === "complete") break;
      await delay(100);
    }

    await delay(settleMs);
  }

  /**
   * Wait for some text to appear on the page.
   *
   * Case-insensitive, because `innerText` returns text as CSS renders it: a
   * label styled `text-transform: uppercase` reads back as DELIVERED however
   * the markup spells it. Matching case there would make these waits fail for
   * a reason that has nothing to do with whether the page works.
   */
  async waitForText(text, timeoutMs = 15000) {
    const deadline = Date.now() + timeoutMs;
    const needle = text.toLowerCase();

    while (Date.now() < deadline) {
      const found = await this.evaluate(
        `document.body.innerText.toLowerCase().includes(${JSON.stringify(needle)})`,
      );
      if (found) return true;
      await delay(200);
    }

    throw new Error(`Timed out waiting for text: ${text}`);
  }

  async text() {
    return this.evaluate("document.body.innerText");
  }

  async fill(selector, value) {
    const ok = await this.evaluate(`(() => {
      const el = document.querySelector(${JSON.stringify(selector)});
      if (!el) return false;
      const setter = Object.getOwnPropertyDescriptor(
        el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype,
        'value',
      ).set;
      setter.call(el, ${JSON.stringify(value)});
      el.dispatchEvent(new Event('input', { bubbles: true }));
      el.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    })()`);

    if (!ok) throw new Error(`No element matched ${selector}`);
  }

  async select(selector, value) {
    const ok = await this.evaluate(`(() => {
      const el = document.querySelector(${JSON.stringify(selector)});
      if (!el) return false;
      const setter = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set;
      setter.call(el, ${JSON.stringify(value)});
      el.dispatchEvent(new Event('change', { bubbles: true }));
      return true;
    })()`);

    if (!ok) throw new Error(`No select matched ${selector}`);
  }

  /**
   * Click something, by CSS selector or by its visible text.
   *
   * A real click dispatched at the element, not a form submitted behind the
   * page's back: if the button is disabled, covered or simply not there, this
   * fails, which is the point.
   */
  async click(selector) {
    const ok = await this.evaluate(`(() => {
      const el = document.querySelector(${JSON.stringify(selector)});
      if (!el || el.disabled) return false;
      el.scrollIntoView({ block: 'center' });
      el.click();
      return true;
    })()`);

    if (!ok) throw new Error(`Could not click ${selector}`);

    await this.waitForIdle();
  }

  async clickText(text, tag = "button") {
    const ok = await this.evaluate(`(() => {
      const nodes = [...document.querySelectorAll(${JSON.stringify(tag)})];
      const el = nodes.find((n) => n.textContent.trim().includes(${JSON.stringify(text)}));
      if (!el || el.disabled) return false;
      el.scrollIntoView({ block: 'center' });
      el.click();
      return true;
    })()`);

    if (!ok) throw new Error(`Could not find a ${tag} containing "${text}"`);

    await this.waitForIdle();
  }

  async setCookie(name, value, url) {
    await this.#send("Network.setCookie", { name, value, url });
  }

  async screenshot(path, { fullPage = false } = {}) {
    const { data } = await this.#send("Page.captureScreenshot", {
      format: "png",
      captureBeyondViewport: fullPage,
    });

    await writeFile(path, Buffer.from(data, "base64"));
  }

  async close() {
    try {
      this.#socket?.close();
    } catch {
      // Already gone.
    }
    this.#process?.kill();
  }
}

export function delay(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}
