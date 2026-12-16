import path from "node:path";
import type { NextConfig } from "next";

import { SECURITY_HEADERS } from "./security-headers";

/*
 * The fleet portal (docs/fleet/README.md): courier companies run their own
 * drivers for TastyLife here. Built like the restaurant portal: a
 * self-contained server in .next/standalone, every API call made on the
 * server with the session token in an httpOnly cookie.
 */
const nextConfig: NextConfig = {
  output: "standalone",
  poweredByHeader: false,
  async headers() {
    return SECURITY_HEADERS;
  },
  outputFileTracingRoot: path.join(__dirname, "../.."),
};

export default nextConfig;
