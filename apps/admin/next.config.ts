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

  // See security-headers.ts.
  async headers() {
    return SECURITY_HEADERS;
  },
  outputFileTracingRoot: path.join(__dirname, "../.."),
};

export default nextConfig;
