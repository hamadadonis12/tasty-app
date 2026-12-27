import { Marked } from "marked";

/**
 * Turns the POS guide (markdown) into HTML for the public developer page.
 * Links to files served beside the page point there; links to internal
 * repository notes keep their words without the link.
 */
/** Files the guide points to that are served next to it. */
const SERVED: Record<string, string> = {
  "pos-openapi.json": "/developers/pos-openapi.json",
  "postman/TastyLife-POS-API.postman_collection.json": "/developers/TastyLife-POS-API.postman_collection.json",
  "postman/TastyLife-POS-Sandbox.postman_environment.json": "/developers/TastyLife-POS-Sandbox.postman_environment.json",
};

export function guideHtml(markdown: string): string {
  const marked = new Marked({ gfm: true });
  marked.use({
    renderer: {
      link({ href, tokens }) {
        const label = this.parser.parseInline(tokens);
        const target = href.startsWith("#") || /^https?:\/\//.test(href) ? href : SERVED[href];
        // Internal notes in the repository are not served: keep their words, drop the link.
        return target ? `<a href="${target}">${label}</a>` : label;
      },
      heading({ tokens, depth }) {
        const text = this.parser.parseInline(tokens);
        const id = text
          .replace(/<[^>]+>/g, "")
          .toLowerCase()
          .replace(/[^a-z0-9 -]/g, "")
          .trim()
          .replace(/ /g, "-");
        return `<h${depth} id="${id}">${text}</h${depth}>`;
      },
    },
  });
  return marked.parse(markdown, { async: false });
}

