import Link from "next/link";

import { SignOutButton } from "@/components/sign-out-button";
import { currentUser, requireSession } from "@/lib/session";

const NAV = [
  { href: "/", label: "Overview" },
  { href: "/deliveries", label: "Deliveries" },
  { href: "/drivers", label: "Drivers" },
  { href: "/restaurants", label: "Restaurants" },
  { href: "/promotions", label: "Promotions" },
  { href: "/audit", label: "Audit" },
];

/**
 * The console shell.
 *
 * The session is checked here rather than in each page, so a route added later
 * cannot be reachable by forgetting a call. The backend checks it again on
 * every request - this redirect is a convenience, not the control.
 */
export default async function ConsoleLayout({ children }: { children: React.ReactNode }) {
  await requireSession();

  const user = await currentUser();

  return (
    <div className="min-h-screen">
      <header className="border-b border-black/10 bg-white">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
          <Link href="/" className="text-base font-semibold">
            TastyLife <span className="font-normal text-black/50">admin</span>
          </Link>

          <nav className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
            {NAV.map((item) => (
              <Link key={item.href} href={item.href} className="text-black/70 hover:text-black">
                {item.label}
              </Link>
            ))}
          </nav>

          <div className="ml-auto flex items-center gap-3 text-sm">
            {user && (
              <span className="text-black/60">
                {user.name} · {user.role_label}
              </span>
            )}
            <SignOutButton />
          </div>
        </div>
      </header>

      <main className="mx-auto max-w-6xl space-y-5 px-4 py-6">{children}</main>
    </div>
  );
}
