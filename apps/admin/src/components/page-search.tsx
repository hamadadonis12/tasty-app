"use client";

import { useRouter } from "next/navigation";
import { useId, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { Icon } from "@/components/icons";

/**
 * The top bar's search. Typing narrows the console's pages (only the ones
 * this person may open); Enter opens the highlighted page, or, when no page
 * matches, the order list searched for what was typed - the same search the
 * Orders page already has. Nothing new is asked of the API.
 */
export function PageSearch({ pages }: { pages: { href: string; label: string }[] }) {
  const t = useT();
  const router = useRouter();
  const id = useId();
  const [query, setQuery] = useState("");
  const [open, setOpen] = useState(false);
  const [index, setIndex] = useState(0);

  const q = query.trim().toLowerCase();
  const matches = q === "" ? [] : pages.filter((p) => p.label.toLowerCase().includes(q)).slice(0, 6);
  const options = [
    ...matches.map((p) => ({ key: p.href, label: p.label, go: () => router.push(p.href) })),
    ...(q
      ? [{ key: "orders", label: t("search.findOrder", { query: query.trim() }), go: () => router.push(`/orders?q=${encodeURIComponent(query.trim().slice(0, 100))}`) }]
      : []),
  ];
  const showing = open && options.length > 0;

  const choose = (i: number) => {
    options[i]?.go();
    setQuery("");
    setOpen(false);
    setIndex(0);
  };

  return (
    <div className="relative w-full max-w-md">
      <label htmlFor={id} className="sr-only">
        {t("search.label")}
      </label>
      <Icon name="search" size={18} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-black/50" />
      <input
        id={id}
        type="search"
        role="combobox"
        aria-expanded={showing}
        aria-controls={`${id}-list`}
        aria-activedescendant={showing ? `${id}-${index}` : undefined}
        autoComplete="off"
        value={query}
        placeholder={t("search.placeholder")}
        onChange={(event) => {
          setQuery(event.target.value);
          setOpen(true);
          setIndex(0);
        }}
        onFocus={() => setOpen(true)}
        onBlur={() => window.setTimeout(() => setOpen(false), 120)}
        onKeyDown={(event) => {
          if (event.key === "ArrowDown") {
            event.preventDefault();
            setIndex((i) => Math.min(i + 1, options.length - 1));
          } else if (event.key === "ArrowUp") {
            event.preventDefault();
            setIndex((i) => Math.max(i - 1, 0));
          } else if (event.key === "Enter" && options.length > 0) {
            event.preventDefault();
            choose(index);
          } else if (event.key === "Escape") {
            setOpen(false);
          }
        }}
        className="min-h-10 w-full rounded-lg border bg-muted/60 pl-9 pr-3 text-sm focus:bg-surface"
      />
      {showing && (
        <ul id={`${id}-list`} role="listbox" className="absolute left-0 right-0 top-full z-50 mt-2 rounded-xl border border-line bg-surface p-1 shadow-lg">
          {matches.length === 0 && <li className="px-3 py-2 text-xs text-black/50">{t("search.noPage")}</li>}
          {options.map((option, i) => (
            <li
              key={option.key}
              id={`${id}-${i}`}
              role="option"
              aria-selected={i === index}
              onMouseDown={(event) => {
                event.preventDefault();
                choose(i);
              }}
              onMouseEnter={() => setIndex(i)}
              className={`flex min-h-10 cursor-pointer items-center rounded-lg px-3 text-sm ${i === index ? "bg-muted text-ink" : "text-black/70"}`}
            >
              {option.label}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
