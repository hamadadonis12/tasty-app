/** @jsxRuntime automatic @jsxImportSource react */
/**
 * A browser page for component tests, in plain Node (tracker AP-21).
 *
 * happy-dom supplies `document` and `window`; React renders into it exactly
 * as in a browser, and the helpers below type, tick and click the way a
 * person does - through the DOM events React listens to - so a test exercises
 * the component's real handlers rather than calling them directly.
 */
import { GlobalRegistrator } from "@happy-dom/global-registrator";

// happy-dom brings its own fetch; the API stand-in in next.ts must keep its.
const apiFetch = globalThis.fetch;
if (!("document" in globalThis)) GlobalRegistrator.register({ url: "http://localhost/" });
globalThis.fetch = apiFetch;

// Tells React these renders happen inside act(), so updates are flushed.
(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

import { isValidElement, type ReactElement, type ReactNode } from "react";

/**
 * Render the server components in a tree (async functions, as Next.js runs
 * them) so the rest can be rendered like any client tree. Server-only
 * components that are not async are left to React.
 */
export async function resolveServer(node: ReactNode): Promise<ReactNode> {
  if (Array.isArray(node)) return Promise.all(node.map(resolveServer));
  if (!isValidElement(node)) return node;

  const element = node as ReactElement<Record<string, unknown>>;
  const kind = element.type;

  if (typeof kind === "function" && kind.constructor.name === "AsyncFunction") {
    return resolveServer(await (kind as (props: unknown) => Promise<ReactNode>)(element.props));
  }

  const { cloneElement } = await import("react");

  /*
   * Server components passed to a component as props other than children
   * (a page header's badges and actions, a tab's content) are rendered on
   * the server too, as Next.js does before handing them to a client
   * component.
   */
  const props: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(element.props)) {
    if (key === "children") continue;
    if (isValidElement(value)) props[key] = await resolveServer(value);
    else if (Array.isArray(value) && value.some((v) => v !== null && typeof v === "object" && !isValidElement(v) && "content" in v)) {
      props[key] = await Promise.all(
        value.map(async (v) => (v !== null && typeof v === "object" && "content" in v ? { ...v, content: await resolveServer((v as { content: ReactNode }).content) } : v)),
      );
    }
  }

  const children = element.props.children as ReactNode | undefined;
  if (children === undefined) return Object.keys(props).length === 0 ? element : cloneElement(element, props);

  return cloneElement(element, props, await resolveServer(children));
}

export type Rendered = {
  container: HTMLElement;
  /** The first element matching, or a clear failure naming what was missing. */
  get: (selector: string) => HTMLElement;
  /** An element whose text is exactly, or contains, `text`. */
  byText: (text: string, selector?: string) => HTMLElement;
  text: () => string;
  unmount: () => Promise<void>;
};

export async function render(ui: ReactNode, locale: "en" | "fr" = "en"): Promise<Rendered> {
  const { act } = await import("react");
  const { createRoot } = await import("react-dom/client");
  const { I18nProvider } = await import("../../src/components/i18n-provider.tsx");

  const resolved = await resolveServer(ui);
  const container = document.createElement("div");
  document.body.append(container);
  const root = createRoot(container);

  await act(async () => {
    root.render(<I18nProvider locale={locale}>{resolved}</I18nProvider>);
  });

  const get = (selector: string): HTMLElement => {
    const found = container.querySelector<HTMLElement>(selector);
    if (!found) throw new Error(`Nothing matches ${selector} in:\n${container.innerHTML}`);
    return found;
  };

  const byText = (text: string, selector = "*"): HTMLElement => {
    const all = Array.from(container.querySelectorAll<HTMLElement>(selector));
    const exact = all.find((el) => el.textContent?.trim() === text);
    const found = exact ?? all.reverse().find((el) => el.textContent?.includes(text));
    if (!found) throw new Error(`No ${selector} with text "${text}" in:\n${container.textContent}`);
    return found;
  };

  return {
    container,
    get,
    byText,
    text: () => container.textContent ?? "",
    unmount: async () => {
      await act(async () => root.unmount());
      container.remove();
    },
  };
}

async function inAct(work: () => void): Promise<void> {
  const { act } = await import("react");
  await act(async () => {
    work();
  });
}

/** Type into a box, as a person would: React sees an input event. */
export async function type(element: HTMLElement, value: string): Promise<void> {
  await inAct(() => {
    const proto = element instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, "value")?.set?.call(element, value);
    element.dispatchEvent(new Event("input", { bubbles: true }));
  });
}

export async function click(element: HTMLElement): Promise<void> {
  await inAct(() => element.click());
}

export async function submit(form: HTMLElement): Promise<void> {
  await inAct(() => {
    form.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
  });
}

/** Let a transition started by a click finish (server actions are async). */
export async function settle(): Promise<void> {
  const { act } = await import("react");
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
}
