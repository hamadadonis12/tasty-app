"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { createContext, useCallback, useContext, useEffect, useRef, useState } from "react";

import { currentAlerts, refreshSidebar, searchFleet, supportChat, writeSupport } from "@/lib/actions";
import { clock } from "@/lib/format";
import type { Alert, SearchResult, Sidebar, SupportChat } from "@/lib/types";
import { BellIcon, SearchIcon } from "./icons";
import { Avatar } from "./kit";
import { useT } from "./i18n";
import { Rail } from "./rail";
import { Notice, Sheet } from "./sheet";

const REFRESH_MS = 30_000;

type Crumb = { label: string; href?: string };
type Frame = { setCrumbs: (crumbs: Crumb[] | null) => void; sidebar: Sidebar | null; connected: boolean };

const FrameContext = createContext<Frame>({ setCrumbs: () => undefined, sidebar: null, connected: true });

export function useFrame(): Frame {
  return useContext(FrameContext);
}

/** A page names the last steps of its breadcrumb (a driver's name, a week). */
export function SetCrumbs({ crumbs }: { crumbs: Crumb[] }) {
  const { setCrumbs } = useFrame();
  const key = JSON.stringify(crumbs);
  useEffect(() => {
    setCrumbs(JSON.parse(key) as Crumb[]);
    return () => setCrumbs(null);
  }, [key, setCrumbs]);
  return null;
}

/**
 * The frame around every page: keeps the side bar's counts fresh, and draws
 * the top bar of the approved design (breadcrumb, search, the live link to
 * TastyLife, "Message TastyLife" and the bell).
 */
export function PortalFrame({
  fleetName,
  timezone,
  initialSidebar,
  rail,
  children,
}: {
  fleetName: string;
  timezone: string;
  initialSidebar: Sidebar | null;
  rail: Omit<React.ComponentProps<typeof Rail>, "sidebar">;
  children: React.ReactNode;
}) {
  const [sidebar, setSidebar] = useState<Sidebar | null>(initialSidebar);
  const [connected, setConnected] = useState(initialSidebar !== null);
  const [crumbs, setCrumbs] = useState<Crumb[] | null>(null);

  useEffect(() => {
    const tick = async () => {
      if (document.visibilityState !== "visible") return;
      const next = await refreshSidebar();
      setConnected(next !== null);
      if (next !== null) setSidebar(next);
    };
    const timer = window.setInterval(tick, REFRESH_MS);
    return () => window.clearInterval(timer);
  }, []);

  const set = useCallback((next: Crumb[] | null) => setCrumbs(next), []);

  return (
    <FrameContext.Provider value={{ setCrumbs: set, sidebar, connected }}>
      <div className="shell">
        <Rail {...rail} sidebar={sidebar} />
        <div className="flex min-w-0 flex-1 flex-col">
          <Topbar fleetName={fleetName} timezone={timezone} crumbs={crumbs} connected={connected} alertCount={sidebar?.badges.live ?? 0} />
          {children}
        </div>
      </div>
    </FrameContext.Provider>
  );
}

function Topbar({ fleetName, timezone, crumbs, connected, alertCount }: { fleetName: string; timezone: string; crumbs: Crumb[] | null; connected: boolean; alertCount: number }) {
  const t = useT();
  const path = usePathname();

  const section: Crumb | null =
    path === "/"
      ? { label: t("nav.live"), href: "/" }
      : path.startsWith("/drivers")
        ? { label: t("nav.drivers"), href: "/drivers" }
        : path.startsWith("/shifts")
          ? { label: t("nav.shifts"), href: "/shifts" }
          : path.startsWith("/money")
            ? { label: t("nav.money"), href: "/money" }
            : path.startsWith("/team")
              ? { label: t("nav.team"), href: "/team" }
              : null;
  const trail: Crumb[] = [...(section ? [section] : []), ...(crumbs ?? [])];

  return (
    <div className="topbar">
      <nav aria-label={t("topbar.breadcrumb")} className="crumbs truncate">
        <span>{fleetName}</span>
        {trail.map((crumb, i) => (
          <span key={`${crumb.label}-${i}`}>
            {" / "}
            {crumb.href && i < trail.length - 1 ? <Link href={crumb.href}>{crumb.label}</Link> : <span aria-current={i === trail.length - 1 ? "page" : undefined}>{crumb.label}</span>}
          </span>
        ))}
      </nav>
      <Search />
      <span
        className="live-pill ml-auto max-lg:hidden"
        role="status"
        style={connected ? { background: "var(--pill-green-bg)", color: "var(--pill-green)" } : { background: "var(--pill-red-bg)", color: "var(--pill-red)" }}
      >
        <span className="h-2 w-2 rounded-full" style={{ background: connected ? "#2DA44E" : "#B3261E" }} />
        {connected ? t("topbar.connected") : t("topbar.disconnected")}
      </span>
      <MessageTastyLife />
      <Bell count={alertCount} timezone={timezone} />
    </div>
  );
}

function Search() {
  const t = useT();
  const router = useRouter();
  const [q, setQ] = useState("");
  const [result, setResult] = useState<SearchResult | null>(null);
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (q.trim().length < 2) return;
    let alive = true;
    const timer = window.setTimeout(async () => {
      const found = await searchFleet(q);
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
    const away = (event: MouseEvent) => {
      if (box.current && !box.current.contains(event.target as Node)) setOpen(false);
    };
    document.addEventListener("mousedown", away);
    return () => document.removeEventListener("mousedown", away);
  }, []);

  const items = q.trim().length < 2 || result === null
    ? []
    : [
        ...result.drivers.map((d) => ({ key: `d-${d.driver_id}`, href: `/drivers/${d.driver_id}`, title: d.name ?? "—", sub: d.plate ?? t("search.driver"), who: d.name })),
        ...result.deliveries.map((d) => ({ key: `o-${d.delivery_id}`, href: `/?delivery=${d.delivery_id}`, title: d.order_reference ?? "—", sub: d.driver ?? t("search.order"), who: null as string | null })),
      ];
  const go = (href: string) => {
    setOpen(false);
    setQ("");
    router.push(href);
  };

  return (
    <div ref={box} className="relative w-full max-w-[440px] flex-1 max-md:hidden">
      <label className="field-box">
        <SearchIcon size={16} />
        <input
          type="search"
          aria-label={t("topbar.search")}
          placeholder={t("topbar.search")}
          value={q}
          role="combobox"
          aria-expanded={open && items.length > 0}
          aria-controls="fleet-search-results"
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
            } else if (event.key === "Escape") {
              setOpen(false);
            }
          }}
        />
      </label>
      {open && q.trim().length >= 2 && result !== null && (
        <div className="dropdown" id="fleet-search-results" role="listbox">
          {items.length === 0 && <p className="m-0 px-2.5 py-2 text-[13px] text-[var(--kit-muted)]">{t("search.none")}</p>}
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
              {item.who !== null ? <Avatar name={item.who} size={28} /> : <span className="pill pill-grey no-dot">TL</span>}
              <span className="min-w-0 flex-1">
                <span className="block truncate font-bold text-[var(--strong)]">{item.title}</span>
                <span className="block truncate text-[12px] text-[var(--kit-muted)]">{item.sub}</span>
              </span>
            </a>
          ))}
        </div>
      )}
    </div>
  );
}

/** "Message TastyLife": the company's chat with TastyLife support. */
function MessageTastyLife() {
  const t = useT();
  const [open, setOpen] = useState(false);
  const [chat, setChat] = useState<SupportChat | undefined>(undefined);
  const [text, setText] = useState("");
  const [result, setResult] = useState<{ ok: boolean; message: string | null } | null>(null);
  const [pending, setPending] = useState(false);
  const end = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    let alive = true;
    const load = async () => {
      const next = await supportChat();
      if (alive && next !== undefined) setChat(next);
    };
    void load();
    const timer = window.setInterval(load, 10_000);
    return () => {
      alive = false;
      window.clearInterval(timer);
    };
  }, [open]);

  useEffect(() => {
    end.current?.scrollIntoView({ block: "end" });
  }, [chat?.messages.length]);

  const messages = chat?.messages.filter((m) => m.author !== "system") ?? [];

  return (
    <>
      <button type="button" className="btn-quiet max-sm:hidden" onClick={() => setOpen(true)}>
        {t("topbar.message")}
      </button>
      <Sheet open={open} title={t("support.title")} intro={t("support.intro")} onClose={() => setOpen(false)}>
        <div className="flex max-h-[46vh] min-h-[160px] flex-col gap-2 overflow-y-auto rounded-xl bg-[var(--kit-seg)] p-3" aria-live="polite">
          {chat === undefined && <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("support.loading")}</p>}
          {chat !== undefined && messages.length === 0 && <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("support.empty")}</p>}
          {messages.map((m) => (
            <div key={m.id} className={`max-w-[85%] rounded-2xl px-3 py-2 text-[13px] whitespace-pre-wrap ${m.author === "customer" ? "self-end bg-[var(--kit-dark)] text-white" : "self-start bg-[var(--kit-field)]"}`}>
              {m.body}
              <div className={`mt-1 text-[11px] ${m.author === "customer" ? "text-white/60" : "text-[var(--kit-muted)]"}`}>
                {m.author === "agent" ? t("support.tastylife") : t("support.you")}
              </div>
            </div>
          ))}
          <div ref={end} />
        </div>
        <form
          className="mt-3 flex flex-col gap-3"
          onSubmit={async (event) => {
            event.preventDefault();
            if (text.trim().length < 2) return;
            setPending(true);
            const answer = await writeSupport(text.trim());
            setPending(false);
            if (answer.ok) {
              setText("");
              setResult(null);
              if (answer.chat) setChat(answer.chat);
            } else {
              setResult(answer);
            }
          }}
        >
          <label className="field">
            <span className="sr-only">{t("support.write")}</span>
            <textarea className="input min-h-[80px]" value={text} maxLength={2000} placeholder={t("support.write")} onChange={(e) => setText(e.target.value)} />
          </label>
          <Notice result={result} />
          <button type="submit" className="btn-ink" disabled={pending || text.trim().length < 2}>
            {pending ? t("common.saving") : t("support.send")}
          </button>
        </form>
      </Sheet>
    </>
  );
}

function Bell({ count, timezone }: { count: number; timezone: string }) {
  const t = useT();
  const [open, setOpen] = useState(false);
  const [alerts, setAlerts] = useState<Alert[] | null>(null);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    let alive = true;
    void currentAlerts().then((next) => {
      if (alive) setAlerts(next ?? []);
    });
    const away = (event: MouseEvent) => {
      if (box.current && !box.current.contains(event.target as Node)) setOpen(false);
    };
    document.addEventListener("mousedown", away);
    return () => {
      alive = false;
      document.removeEventListener("mousedown", away);
    };
  }, [open]);

  return (
    <div ref={box} className="relative">
      <button
        type="button"
        aria-label={count > 0 ? t("topbar.alertsCount", { count }) : t("topbar.alerts")}
        aria-expanded={open}
        className="btn-quiet relative !h-[38px] !w-[38px] !p-0"
        onClick={() => setOpen((o) => !o)}
      >
        <BellIcon />
        {count > 0 && <span className="absolute top-1.5 right-[7px] h-2 w-2 rounded-full border-2 border-white bg-[#B3261E]" />}
      </button>
      {open && (
        <div className="dropdown !left-auto w-[340px]" role="dialog" aria-label={t("topbar.alerts")}>
          <div className="px-2.5 pt-1.5 pb-2 text-[13px] font-extrabold text-[var(--strong)]">{t("live.needsYou")}</div>
          {alerts === null && <p className="m-0 px-2.5 pb-2 text-[13px] text-[var(--kit-muted)]">{t("support.loading")}</p>}
          {alerts !== null && alerts.length === 0 && <p className="m-0 px-2.5 pb-2 text-[13px] text-[var(--kit-muted)]">{t("live.allGood")}</p>}
          {alerts?.slice(0, 8).map((a, i) => (
            <Link key={`${a.kind}-${a.driver_id}-${i}`} href={a.driver_id ? `/drivers/${a.driver_id}` : "/"} onClick={() => setOpen(false)}>
              <span className={`pill ${a.kind === "late" ? "pill-red" : a.kind === "cash_limit" ? "pill-amber" : "pill-grey"}`}>{t(`alert.kind.${a.kind}`)}</span>
              <span className="min-w-0 flex-1 truncate">{a.name ?? "—"}</span>
              <span className="num text-[12px] text-[var(--kit-muted)]">{a.minutes > 0 ? t("common.minutes", { count: a.minutes }) : clock(null, timezone)}</span>
            </Link>
          ))}
        </div>
      )}
    </div>
  );
}
