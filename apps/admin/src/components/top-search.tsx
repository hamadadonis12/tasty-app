"use client";

import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { Icon } from "@/components/icons";
import { searchConsole, type AdminSearch } from "@/lib/shell-actions";

/**
 * The top bar's search of the approved design: orders by reference, people
 * by name or phone number, restaurants by name, and the console's own pages.
 * Ctrl K (⌘K on a Mac) puts the cursor in it from anywhere.
 */
export function TopSearch({ pages }: { pages: { href: string; label: string }[] }) {
  const t = useT();
  const router = useRouter();
  const [q, setQ] = useState("");
  const [result, setResult] = useState<AdminSearch | null>(null);
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const box = useRef<HTMLDivElement>(null);
  const field = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (q.trim().length < 2) return;
    let alive = true;
    const timer = window.setTimeout(async () => {
      const found = await searchConsole(q);
      if (alive) {
        setResult(found);
        setActive(0);
      }
    }, 220);
    return () => {
      alive = false;
      window.clearTimeout(timer);
    };
  }, [q]);

  useEffect(() => {
    const away = (event: PointerEvent) => {
      if (box.current && !box.current.contains(event.target as Node)) setOpen(false);
    };
    const shortcut = (event: KeyboardEvent) => {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === "k") {
        event.preventDefault();
        field.current?.focus();
        setOpen(true);
      }
    };
    window.addEventListener("pointerdown", away);
    window.addEventListener("keydown", shortcut);
    return () => {
      window.removeEventListener("pointerdown", away);
      window.removeEventListener("keydown", shortcut);
    };
  }, []);

  const term = q.trim().toLowerCase();
  const pageHits = term.length < 2 ? [] : pages.filter((p) => p.label.toLowerCase().includes(term)).slice(0, 4);
  const groups: { title: string; items: { key: string; href: string; title: string; sub?: string }[] }[] =
    term.length < 2
      ? []
      : [
          { title: t("search.orders"), items: (result?.orders ?? []).map((o) => ({ key: `o-${o.id}`, href: `/orders/${o.id}`, title: o.reference, sub: [o.restaurant, o.customer].filter(Boolean).join(" · ") })) },
          { title: t("search.customers"), items: (result?.customers ?? []).map((c) => ({ key: `c-${c.id}`, href: `/customers/${c.id}`, title: c.name, sub: c.phone ?? undefined })) },
          { title: t("search.drivers"), items: (result?.drivers ?? []).map((d) => ({ key: `d-${d.id}`, href: `/drivers/${d.id}`, title: d.name, sub: d.phone ?? undefined })) },
          { title: t("search.restaurants"), items: (result?.restaurants ?? []).map((r) => ({ key: `r-${r.id}`, href: `/restaurants/${r.id}`, title: r.name })) },
          { title: t("search.pages"), items: pageHits.map((p) => ({ key: `p-${p.href}`, href: p.href, title: p.label })) },
        ].filter((g) => g.items.length > 0);
  const flat = groups.flatMap((g) => g.items);

  const go = (href: string) => {
    setOpen(false);
    setQ("");
    setResult(null);
    router.push(href);
  };

  return (
    <div ref={box} className="relative w-full">
      <label className="tl-search">
        <Icon name="search" size={16} />
        <input
          ref={field}
          type="search"
          role="combobox"
          aria-expanded={open && flat.length > 0}
          aria-controls="admin-search-results"
          aria-label={t("search.placeholder")}
          placeholder={t("search.placeholder")}
          value={q}
          autoComplete="off"
          onFocus={() => setOpen(true)}
          onChange={(event) => {
            setQ(event.target.value);
            setOpen(true);
          }}
          onKeyDown={(event) => {
            if (event.key === "ArrowDown") {
              event.preventDefault();
              setActive((i) => Math.min(flat.length - 1, i + 1));
            } else if (event.key === "ArrowUp") {
              event.preventDefault();
              setActive((i) => Math.max(0, i - 1));
            } else if (event.key === "Enter") {
              event.preventDefault();
              if (flat[active]) go(flat[active].href);
              else if (term.length >= 2) go(`/orders?q=${encodeURIComponent(q.trim().slice(0, 100))}`);
            } else if (event.key === "Escape") {
              setOpen(false);
              field.current?.blur();
            }
          }}
        />
        <kbd className="hidden font-sans rounded-md border border-[var(--kit-field-line)] bg-[#faf8f5] px-1.5 text-[11px] font-bold text-ink-muted sm:inline dark:bg-transparent">
          Ctrl K
        </kbd>
      </label>
      {open && term.length >= 2 && result !== null && (
        <div className="tl-dropdown max-h-[70vh] overflow-y-auto" id="admin-search-results" role="listbox">
          {flat.length === 0 && <p className="m-0 px-2.5 py-2 text-[13px] text-ink-muted">{t("search.none")}</p>}
          {groups.map((group) => (
            <div key={group.title}>
              <p className="m-0 px-2.5 pb-1 pt-2 text-[11px] font-bold text-ink-muted">{group.title}</p>
              {group.items.map((item) => {
                const i = flat.indexOf(item);
                return (
                  <a
                    key={item.key}
                    href={item.href}
                    role="option"
                    aria-selected={i === active}
                    onClick={(event) => {
                      event.preventDefault();
                      go(item.href);
                    }}
                  >
                    <span className="min-w-0 flex-1">
                      <span className="block truncate font-bold text-ink">{item.title}</span>
                      {item.sub && <span className="block truncate text-xs text-ink-muted">{item.sub}</span>}
                    </span>
                  </a>
                );
              })}
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
