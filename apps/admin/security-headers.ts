/**
 * The console's response headers, in the order Next.js applies them: when
 * two rules set the same header for a path, the later one wins.
 */
export type HeaderRule = { source: string; headers: { key: string; value: string }[] };

export const SECURITY_HEADERS: HeaderRule[] = [
  {
    source: "/:path*",
    headers: [
      // Not framed by another site (clickjacking).
      { key: "X-Frame-Options", value: "DENY" },
      { key: "Content-Security-Policy", value: "frame-ancestors 'none'; base-uri 'self'; form-action 'self'" },
      { key: "X-Content-Type-Options", value: "nosniff" },
      /*
       * Never the path or query (tracker NF-162): links in invitation and
       * reset e-mails carry a one-time token in the address, and the
       * set-password page's own scripts and styles sent it on as the Referer,
       * into the access log. Not "no-referrer": that also blanks the Origin
       * of the console's own form posts, which Next.js then refuses as a
       * cross-site Server Action.
       */
      { key: "Referrer-Policy", value: "strict-origin" },
      { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=()" },
      { key: "Strict-Transport-Security", value: "max-age=31536000; includeSubDomains" },
    ],
  },
];

/** "/:path*" → a test for a request path (only the forms used above). */
function matches(source: string, path: string): boolean {
  const prefix = source.replace(/\/:path\*$/, "");
  return prefix === "" || path === prefix || path.startsWith(`${prefix}/`);
}

/** The headers a path ends up with: later rules override earlier ones. */
export function headersFor(path: string, rules: HeaderRule[] = SECURITY_HEADERS): Record<string, string> {
  const result: Record<string, string> = {};
  for (const rule of rules) {
    if (!matches(rule.source, path)) continue;
    for (const { key, value } of rule.headers) result[key] = value;
  }
  return result;
}
