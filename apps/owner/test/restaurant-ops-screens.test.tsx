/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import "./support/next.ts";
import { click, render, settle, type Rendered } from "./support/dom.tsx";

/**
 * The busy and pause buttons and the automatic acceptance settings, used
 * the way a kitchen uses them, in English and French. The server actions
 * are stood in for; test/restaurant-ops.test.ts checks what they send.
 */
type Result = { ok: boolean; message: string | null };
const calls: { name: string; args: unknown[] }[] = [];
let nextResult: Result = { ok: true, message: null };

const action =
  (name: string) =>
  async (...args: unknown[]): Promise<Result> => {
    calls.push({ name, args });
    return nextResult;
  };

mock.module(new URL("../src/lib/ops-actions.ts", import.meta.url).href, {
  namedExports: Object.fromEntries(
    ["goBusy", "pauseBranch", "resumeBranch", "saveAutoAccept", "saveSpecialDay", "removeSpecialDay", "saveChannelHours", "autoAcceptedOrders"].map(
      (n) => [n, action(n)],
    ),
  ),
});
mock.module(new URL("../src/lib/actions.ts", import.meta.url).href, {
  namedExports: Object.fromEntries(["endBusy", "saveHours"].map((n) => [n, action(n)])),
});

let opsUi: typeof import("../src/components/ops-controls.tsx");
let autoUi: typeof import("../src/components/auto-accept-settings.tsx");

before(async () => {
  opsUi = await import("../src/components/ops-controls.tsx");
  autoUi = await import("../src/components/auto-accept-settings.tsx");
});

let view: Rendered | null = null;

beforeEach(() => {
  calls.length = 0;
  nextResult = { ok: true, message: null };
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const button = (label: string) => view!.byText(label, "button") as HTMLButtonElement;

const controls = (props: Partial<Parameters<typeof import("../src/components/ops-controls.tsx").OpsControls>[0]> = {}) => (
  <opsUi.OpsControls
    branchId="b-1"
    busy={null}
    pause={null}
    busyChoices={[15, 30, 45]}
    pauseChoices={[15, 30, 60]}
    timezone="Africa/Kinshasa"
    locale="en"
    {...props}
  />
);

describe("busy and pause", () => {
  it("goes busy in one tap", async () => {
    view = await render(controls());
    // Open is the selected card (agreed design); Busy opens its choices.
    assert.match(view.text(), /SelectedOpen/);

    await click(button("Customers see a longer wait"));
    await click(button("+30 minutes"));
    await settle();
    assert.deepEqual(calls, [{ name: "goBusy", args: ["b-1", 30] }]);
  });

  it("pauses for a while or for the rest of the day", async () => {
    view = await render(controls());

    await click(button("You disappear from the app"));
    await click(button("Pause 15 min"));
    await settle();
    await click(button("Pause for the rest of the day"));
    await settle();

    assert.equal(calls[0].name, "pauseBranch");
    assert.deepEqual(calls[0].args.slice(0, 2), ["b-1", 15]);
    assert.deepEqual(calls[1].args.slice(0, 2), ["b-1", null]);
  });

  it("shows a running pause with its countdown and resumes", async () => {
    const until = new Date(Date.now() + 10 * 60 * 1000).toISOString();
    view = await render(controls({ pause: { id: "p-1", started_at: until, until, seconds_left: 600, reason: "paused" } }));

    assert.match(view.text(), /Paused/);
    assert.match(view.text(), /\D(9|10):\d\d\D/);

    await click(button("Take orders again now"));
    await settle();
    assert.deepEqual(calls, [{ name: "resumeBranch", args: ["b-1"] }]);
  });

  it("speaks French", async () => {
    view = await render(controls(), "fr");
    assert.match(view.text(), /Les commandes arrivent normalement/);
    await click(button("Vous disparaissez"));
    assert.ok(button("Pause jusqu'à la fin de la journée"));
  });

  it("shows the API's reason when it refuses", async () => {
    nextResult = { ok: false, message: "The branch has no more opening hours today, so there is nothing to pause." };
    view = await render(controls());

    await click(button("You disappear from the app"));
    await click(button("Pause for the rest of the day"));
    await settle();
    assert.match(view.text(), /nothing to pause/);
  });
});

describe("automatic acceptance", () => {
  const settings = {
    enabled: false,
    owner_choice: false,
    channels: ["delivery", "pickup"] as ("delivery" | "pickup")[],
    preparation_minutes: null,
    default_preparation_minutes: 20,
    set_by_tastylife: null,
    note: null,
  };

  it("switches on for the channels chosen", async () => {
    view = await render(<autoUi.AutoAcceptSettings branchId="b-1" settings={settings} />);

    await click(view.byText("Accept new orders without pressing Accept", "label").querySelector("input")!);
    await click(view.byText("Pickup", "label").querySelector("input")!);
    await click(button("Save"));
    await settle();

    assert.deepEqual(calls, [{ name: "saveAutoAccept", args: ["b-1", { enabled: true, channels: ["delivery"], preparation_minutes: null }] }]);
  });

  it("says when TastyLife decided it", async () => {
    view = await render(
      <autoUi.AutoAcceptSettings branchId="b-1" settings={{ ...settings, enabled: false, owner_choice: true, set_by_tastylife: "off", note: "Late orders" }} />,
    );
    assert.match(view.text(), /Switched off by TastyLife for this branch — Late orders/);
  });
});
