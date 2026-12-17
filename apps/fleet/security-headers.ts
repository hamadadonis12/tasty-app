/**
 * The portal's response headers. Nothing may show the fleet portal in a
 * frame (clickjacking); the edge (deploy/Caddyfile) adds the full content
 * policy, with the map tile server allowed.
 */
export type HeaderRule = { source: string; headers: { key: string; value: string }[] };

export const SECURITY_HEADERS: HeaderRule[] = [
  {
    source: "/:path*",
    headers: [
      { key: "X-Frame-Options", value: "DENY" },
      { key: "Content-Security-Policy", value: "frame-ancestors 'none'; base-uri 'self'; form-action 'self'" },
      { key: "X-Content-Type-Options", value: "nosniff" },
      // Never the path or query: invitation links carry a one-time token (NF-162).
      { key: "Referrer-Policy", value: "strict-origin" },
      { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
      { key: "Strict-Transport-Security", value: "max-age=31536000; includeSubDomains" },
    ],
  },
];
