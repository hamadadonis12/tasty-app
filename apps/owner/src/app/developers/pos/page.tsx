import { readFileSync } from "node:fs";
import path from "node:path";

import { guideHtml } from "@/lib/pos-guide";
import type { Metadata } from "next";

/**
 * The POS integration guide, open to anyone with the link and no sign-in.
 *
 * A restaurant sends this link to the company behind its till ("Copy
 * developer link" on Integrations), so that company can build the
 * connection without a TastyLife account. The text is a copy of
 * docs/integrations/pos-api.md kept beside the portal, because the portal's
 * image is built without the docs folder; a test keeps the two the same.
 * Drawn once at build time.
 */
export const dynamic = "force-static";

export const metadata: Metadata = {
  title: "TastyLife POS integration API",
  robots: { index: false },
};

export default function PosGuidePage() {
  const markdown = readFileSync(path.join(process.cwd(), "content/pos-api.md"), "utf8");
  return (
    <main className="w-full flex-1 bg-paper px-5 py-10 sm:px-8">
      <article className="tl-guide mx-auto max-w-3xl rounded-panel border bg-surface p-6 sm:p-10" dangerouslySetInnerHTML={{ __html: guideHtml(markdown) }} />
    </main>
  );
}
