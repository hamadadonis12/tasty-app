import Link from "next/link";
import { redirect } from "next/navigation";

import { ApiError } from "@/lib/api";
import { ErrorPanel } from "@/components/ui";
import { BranchSelector } from "@/components/branch-selector";
import { SignOutButton } from "@/components/sign-out-button";
import { ownedRestaurants, requireSession, selectedBranch } from "@/lib/session";

const NAV = [
  { href: "/", label: "Dashboard" },
  { href: "/orders", label: "Orders" },
  { href: "/menu", label: "Menu" },
  { href: "/hours", label: "Hours" },
  { href: "/reports", label: "Reports" },
];

/**
 * The portal shell: who is signed in, which branch they are working on, and
 * the five places they can go.
 *
 * The branch selector is global on purpose. Every page below is scoped to one
 * branch, and a kitchen with two sites needs to know which one it is looking at
 * without reading the content to work it out.
 */
export default async function PortalLayout({ children }: { children: React.ReactNode }) {
  await requireSession();

  let restaurants;

  try {
    restaurants = await ownedRestaurants();
  } catch (error) {
    if (error instanceof ApiError && error.endsSession) redirect("/login");

    return (
      <main className="mx-auto max-w-2xl p-6">
        <ErrorPanel
          title="Could not load your restaurants"
          detail={error instanceof ApiError ? error.message : "Unknown error."}
        />
      </main>
    );
  }

  const branch = await selectedBranch(restaurants);
  const branches = restaurants.flatMap((r) =>
    r.branches.map((b) => ({ ...b, restaurant: r.name })),
  );

  return (
    <div className="min-h-screen">
      <header className="sticky top-0 z-10 border-b border-black/10 bg-paper/95 backdrop-blur">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-3 px-4 py-3">
          <Link href="/" className="text-lg font-semibold">
            TastyLife
          </Link>

          <span className="hidden text-sm text-black/50 sm:inline">
            {restaurants.map((r) => r.name).join(", ")}
          </span>

          <div className="ml-auto flex items-center gap-2">
            <BranchSelector branches={branches} selected={branch.id} />
            <SignOutButton />
          </div>
        </div>

        <nav className="mx-auto max-w-6xl overflow-x-auto px-4 pb-2">
          <ul className="flex gap-1">
            {NAV.map((item) => (
              <li key={item.href}>
                <Link
                  href={item.href}
                  className="inline-block rounded-lg px-3 py-2 text-sm font-medium hover:bg-black/5"
                >
                  {item.label}
                </Link>
              </li>
            ))}
          </ul>
        </nav>
      </header>

      <main className="mx-auto max-w-6xl space-y-4 px-4 py-5">{children}</main>
    </div>
  );
}
