"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";

/**
 * A menu entry that says when it is the page on screen (audit OP-18), for
 * screen readers (aria-current) and by eye.
 */
export function NavLink({ href, children }: { href: string; children: React.ReactNode }) {
  const pathname = usePathname();
  const current = href === "/" ? pathname === "/" : pathname === href || pathname.startsWith(`${href}/`);

  return (
    <Link
      href={href}
      aria-current={current ? "page" : undefined}
      className={`inline-block rounded-lg px-3 py-2 text-sm font-medium ${
        current ? "bg-primary text-on-primary" : "hover:bg-black/5"
      }`}
    >
      {children}
    </Link>
  );
}
