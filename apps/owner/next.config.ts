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

  // No "X-Powered-By: Next.js" (audits AP-17, OP-15).
  poweredByHeader: false,

  // Dish photos go through a server action; the API takes up to 5 MB.
  experimental: { serverActions: { bodySizeLimit: "6mb" } },

  async headers() {
    return [
      {
        source: "/:path*",
        headers: [
          // Not framed by another site (clickjacking).
          { key: "X-Frame-Options", value: "DENY" },
          { key: "Content-Security-Policy", value: "frame-ancestors 'none'; base-uri 'self'; form-action 'self'" },
          { key: "X-Content-Type-Options", value: "nosniff" },
          { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
          { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
          { key: "Strict-Transport-Security", value: "max-age=31536000; includeSubDomains" },
        ],
      },
    ];
  },
  outputFileTracingRoot: path.join(__dirname, "../.."),
};

export default nextConfig;
