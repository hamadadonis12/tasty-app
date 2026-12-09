import path from "node:path";
import type { NextConfig } from "next";

import { SECURITY_HEADERS } from "./security-headers";

const nextConfig: NextConfig = {
  /*
   * A self-contained server in .next/standalone: `node server.js` runs the
   * portal on any host with Node, without installing the workspace there.
   * Tracing starts at the repository root because dependencies are hoisted
   * by the pnpm workspace.
   */
  output: "standalone",

  // No "X-Powered-By: Next.js" (audits AP-17, OP-15).
  poweredByHeader: false,

  // Dish photos go through a server action; the API takes up to 5 MB.
  experimental: { serverActions: { bodySizeLimit: "6mb" } },

  // See security-headers.ts: no framing, except the kitchen ticket by the portal itself.
  async headers() {
    return SECURITY_HEADERS;
  },
  outputFileTracingRoot: path.join(__dirname, "../.."),
};

export default nextConfig;
