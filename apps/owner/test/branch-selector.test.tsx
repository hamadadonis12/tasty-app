/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, describe, it, mock } from "node:test";

import { render, type Rendered } from "./support/dom.tsx";

/**
 * The branch picker in the top bar (staging report, item 18): on a phone it
 * shares the bar with three buttons, so it says no more than it must.
 */
mock.module(new URL("../src/lib/actions.ts", import.meta.url).href, {
  namedExports: { switchBranch: async () => undefined },
});

let selector: typeof import("../src/components/branch-selector.tsx");

before(async () => {
  selector = await import("../src/components/branch-selector.tsx");
});

let view: Rendered | null = null;

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const options = () => Array.from(view!.container.querySelectorAll("option")).map((o) => o.textContent);

describe("the branch picker", () => {
  it("shows only the branch name when every branch is one restaurant's", async () => {
    view = await render(
      <selector.BranchSelector
        selected="b-1"
        branches={[
          { id: "b-1", name: "Gombe", restaurant: "Burger Lab", is_open: true },
          { id: "b-2", name: "Limete", restaurant: "Burger Lab", is_open: true },
        ]}
      />,
    );

    assert.deepEqual(options(), ["Gombe", "Limete", "All branches (read-only)"]);
    assert.equal(view.get("select").className.includes(" max-w-xs"), false, "takes the room it has on a phone");
  });

  it("keeps the restaurant's name when there are several restaurants", async () => {
    view = await render(
      <selector.BranchSelector
        selected="b-1"
        branches={[
          { id: "b-1", name: "Gombe", restaurant: "Burger Lab", is_open: true },
          { id: "b-3", name: "Bandal", restaurant: "Shawar'Mama", is_open: true },
        ]}
      />,
    );

    assert.deepEqual(options().slice(0, 2), ["Burger Lab · Gombe", "Shawar'Mama · Bandal"]);
  });
});
