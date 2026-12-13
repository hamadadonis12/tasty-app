/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, describe, it } from "node:test";

import { click, render, type Rendered } from "./support/dom.tsx";
import { LimitedChoices } from "../src/components/limited-choices.tsx";

/** Cuisines and tags with a limit (staging report, S14). */
let view: Rendered | null = null;

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const options = ["grill", "pizza", "burgers", "chicken"].map((code, i) => ({ code, name: code, selected: i < 2 }));

describe("choices with a limit", () => {
  it("stops at the limit on screen and says why", async () => {
    view = await render(<LimitedChoices name="cuisines" legend="Cuisines (up to 3)" max={3} options={options} />);
    const box = (code: string) => view!.get(`input[value="${code}"]`) as HTMLInputElement;

    assert.match(view.text(), /You can choose 1 more/);
    await click(box("burgers"));
    assert.equal(box("chicken").disabled, true, "a fourth cannot be ticked");
    assert.match(view.text(), /You have chosen 3, the most allowed/);

    await click(box("grill"));
    assert.equal(box("chicken").disabled, false, "unticking one frees a place");
  });
});
