import path from "node:path";
import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  /*
   * A self-contained server in .next/standalone: `node server.js` runs the
   * portal on any host with Node, without installing the workspace there.
   * Tracing starts at the repository root because dependencies are hoisted
   * by the pnpm workspace.
   */
  output: "standalone",
  outputFileTracingRoot: path.join(__dirname, "../.."),
};

export default nextConfig;
