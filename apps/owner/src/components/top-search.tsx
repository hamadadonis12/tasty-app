"use client";

import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { Icon } from "@/components/icons";
import { searchPortal, type OwnerSearch } from "@/lib/actions";

/** The top bar's search of the approved design: orders by reference or customer, dishes by name. */
export function TopSearch({ branch }: { branch: string }) {
  const t = useT();
  const router = useRouter();
  const [q, setQ] = useState("");
  const [result, setResult] = useState<OwnerSearch | null>(null);
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (q.trim().length < 2) return;
    let alive = true;
    const timer = window.setTimeout(async () => {
      const found = await searchPortal(branch, q);
      if (alive) {
        setResult(found);
        setActive(0);
      }
    }, 220);
    return () => {
      alive = false;
      window.clearTimeout(timer);
    };
  }, [q, branch]);

  useEffect(() => {
    const away = (event: PointerEvent) => {
      if (box.current && !box.current.contains(event.target as Node)) setOpen(false);
    };
    window.addEventListener("pointerdown", away);
    return () => window.removeEventListener("pointerdown", away);
  }, []);

  const items =
    q.trim().length < 2 || result === null
      ? []
      : [
          ...result.orders.map((o) => ({ key: `o-${o.id}`, href: `/orders/${o.id}`, title: o.reference, sub: o.customer ?? t("search.order") })),
          ...result.dishes.map((d) => ({ key: `d-${d.id}`, href: `/menu?item=${d.id}`, title: d.name, sub: d.category ?? t("search.dish") })),
        ];
  const go = (href: string) => {
    setOpen(false);
    setQ("");
    router.push(href);
  };

  return (
    <div ref={box} className="relative w-full max-w-[440px] flex-1 max-md:hidden">
      <label className="tl-search">
        <Icon name="search" size={16} />
        <input
          type="search"
          role="combobox"
          aria-expanded={open && items.length > 0}
          aria-controls="owner-search-results"
          aria-label={t("search.placeholder")}
          placeholder={t("search.placeholder")}
          value={q}
          onFocus={() => setOpen(true)}
          onChange={(event) => {
            setQ(event.target.value);
            setOpen(true);
          }}
          onKeyDown={(event) => {
            if (event.key === "ArrowDown") {
              event.preventDefault();
              setActive((i) => Math.min(items.length - 1, i + 1));
            } else if (event.key === "ArrowUp") {
              event.preventDefault();
              setActive((i) => Math.max(0, i - 1));
            } else if (event.key === "Enter" && items[active]) {
              event.preventDefault();
              go(items[active].href);
            } else if (event.key === "Escape") setOpen(false);
          }}
        />
      </label>
      {open && q.trim().length >= 2 && result !== null && (
        <div className="tl-dropdown" id="owner-search-results" role="listbox">
          {items.length === 0 && <p className="m-0 px-2.5 py-2 text-[13px] text-ink-muted">{t("search.none")}</p>}
          {items.map((item, i) => (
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
                <span className="block truncate text-xs text-ink-muted">{item.sub}</span>
              </span>
            </a>
          ))}
        </div>
      )}
    </div>
  );
}
