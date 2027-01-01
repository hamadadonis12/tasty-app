"use client";

import { createContext, useContext, useMemo, useState, type ReactNode } from "react";

import { useT } from "@/components/i18n-provider";
import type { StatusLook } from "@/lib/catalogue-types";
import { money } from "@/lib/format";

/** What the restaurant has changed on the Listing page and not saved yet. */
type Draft = { cover?: string; logo?: string; cuisines?: string[]; tags?: string[]; closed?: StatusLook["closed"]; busy?: StatusLook["busy"]; focus?: "busy" | "closed" };

type DraftContext = {
  draft: Draft;
  change: (patch: Draft) => void;
};

const Context = createContext<DraftContext | null>(null);

/**
 * Holds the Listing page's unsaved changes so the phone preview can show
 * them before Save. When a save comes back, the page's saved values change
 * and the draft is cleared: "Live now" then shows what was just saved.
 */
export function ListingDraftProvider({ saved, children }: { saved: string; children: ReactNode }) {
  const [draft, setDraft] = useState<Draft>({});
  const [savedSeen, setSavedSeen] = useState(saved);
  // A save came back with new values: start again from them.
  if (savedSeen !== saved) {
    setSavedSeen(saved);
    setDraft({});
  }
  const value = useMemo<DraftContext>(() => ({ draft, change: (patch) => setDraft((d) => ({ ...d, ...patch })) }), [draft]);

  return <Context.Provider value={value}>{children}</Context.Provider>;
}

/** Outside the Listing page there is no preview, so a change goes nowhere. */
export function useListingDraft(): DraftContext["change"] {
  return useContext(Context)?.change ?? (() => {});
}

/**
 * A picture's file field: choosing a file shows it in the preview at once;
 * the restaurant still presses the button to publish it.
 */
export function DraftPictureInput({ kind, label, className }: { kind: "cover" | "logo" | null; label: string; className: string }) {
  const change = useListingDraft();

  return (
    <input
      type="file"
      name="image"
      accept="image/jpeg,image/png,image/webp"
      aria-label={label}
      className={className}
      onChange={(event) => {
        const file = event.currentTarget.files?.[0];
        if (kind !== null && file) change({ [kind]: URL.createObjectURL(file) });
      }}
    />
  );
}

export type PreviewDish = { id: string; name: string; description: string | null; price_centimes: number; image: string | null };

export type PreviewData = {
  name: string;
  cover: string | null;
  /** The branch has its own cover, so a new restaurant cover does not show here. */
  coverIsBranch: boolean;
  logo: string | null;
  cuisines: string[];
  district: string;
  rating: { average: number | null; count: number };
  offers: string[];
  categories: string[];
  section: { name: string; count: number } | null;
  dishes: PreviewDish[];
  currency: string;
  look: StatusLook;
};

type Shown = "open" | "busy" | "closed";

/**
 * The restaurant's page as the customer app draws it (the app's restaurant
 * screen: photo, white card, Menu and Info, section pills, dish cards), made
 * from what is saved ("Live now") or with the changes not saved yet.
 */
export function ListingPreview({ live, allCuisines, ratingLine }: { live: PreviewData; allCuisines: { code: string; name: string }[]; ratingLine: string }) {
  const t = useT();
  const draft = useContext(Context)?.draft ?? {};
  const changed = Object.keys(draft).length > 0;
  // A change shows itself unless "Live now" is picked; with nothing unsaved it is the live page.
  const [pick, setView] = useState<"live" | "draft">("draft");
  const view = changed ? pick : "live";

  const [state, setState] = useState<Shown>("open");
  // Picking a closed or busy style shows that moment in the phone.
  const [focusSeen, setFocusSeen] = useState(draft.focus);
  if (focusSeen !== draft.focus) {
    setFocusSeen(draft.focus);
    if (draft.focus) setState(draft.focus);
  }
  const shown: PreviewData =
    view === "draft" && changed
      ? {
          ...live,
          look: { closed: draft.closed ?? live.look.closed, busy: draft.busy ?? live.look.busy },
          cover: live.coverIsBranch ? live.cover : (draft.cover ?? live.cover),
          logo: draft.logo ?? live.logo,
          cuisines: draft.cuisines ? draft.cuisines.map((code) => allCuisines.find((c) => c.code === code)?.name ?? code) : live.cuisines,
        }
      : live;

  return (
    <aside aria-label={t("listing.preview")} className="rounded-panel border bg-surface p-5 xl:sticky xl:top-[calc(var(--tl-topbar-height)+1.5rem)]">
      <h2 className="text-center text-sm font-semibold text-ink-muted">{t("listing.preview")}</h2>
      <div role="group" aria-label={t("listing.preview")} className="tl-seg mx-auto mt-3 flex w-fit">
        <button type="button" aria-pressed={view === "live"} onClick={() => setView("live")}>
          {t("listing.liveNow")}
        </button>
        <button type="button" aria-pressed={view === "draft"} disabled={!changed} className="disabled:cursor-not-allowed disabled:opacity-50" onClick={() => setView("draft")}>
          {t("listing.withChanges")}
        </button>
      </div>
      <div role="group" aria-label={t("listing.previewState")} className="tl-seg mx-auto mt-2 flex w-fit">
        {(["open", "busy", "closed"] as const).map((s) => (
          <button key={s} type="button" aria-pressed={state === s} onClick={() => setState(s)}>
            {t(`listing.state.${s}`)}
          </button>
        ))}
      </div>
      <Phone data={shown} state={state} t={t} />
      <p className="mt-4 text-sm font-semibold text-ink">{ratingLine}</p>
      <p className={`mt-1 text-sm font-semibold ${changed ? "text-warning" : "text-ink"}`} aria-live="polite">
        {changed ? t("listing.notSavedYet") : t("listing.upToDate")}
      </p>
      <p className="mt-1 text-xs text-ink-subtle">{t("listing.previewSaveHint")}</p>
      {state !== "open" && <p className="mt-1 text-xs text-ink-subtle">{t("listing.exampleTimes")}</p>}
    </aside>
  );
}

function Phone({ data, state, t }: { data: PreviewData; state: Shown; t: ReturnType<typeof useT> }) {
  const initials = data.name.slice(0, 2).toUpperCase();
  const logo = (size: number) => (
    <span
      aria-hidden="true"
      className="inline-flex flex-none items-center justify-center rounded-xl bg-[#1f1a14] bg-cover bg-center font-bold text-[#ff9930]"
      style={{ width: size, height: size, fontSize: size / 3, ...(data.logo ? { backgroundImage: `url("${data.logo}")` } : {}) }}
    >
      {data.logo ? "" : initials}
    </span>
  );
  const greyed = state === "closed" && data.look.closed === "greyed";
  const banner =
    state === "closed" && data.look.closed === "banner"
      ? { text: t("listing.closedBanner", { time: "11:00" }), tone: "bg-[#f3efec] text-[#3d3833]" }
      : state === "busy" && data.look.busy === "banner"
        ? { text: t("listing.busyBanner", { minutes: 15 }), tone: "bg-[#fff1e2] text-[#895100]" }
        : null;
  const badge = state === "busy" && data.look.busy === "badge";
  const facts = [data.rating.average === null ? t("listing.newOnTastyLife") : `★ ${data.rating.average.toFixed(1)} (${data.rating.count})`];

  return (
    // The app is drawn at its own size (390 wide) and scaled to the column.
    <div className="mx-auto mt-3 w-[17rem] rounded-[2.5rem] bg-[#141414] p-[7px] shadow-xl">
      <div className="relative h-[33rem] overflow-hidden rounded-[2.1rem] bg-[#fcf9f8]" aria-hidden="true">
        {greyed && (
          <div data-testid="preview-closed-card" className="absolute inset-0 z-[2] flex items-center justify-center">
            <div className="w-[11rem] rounded-2xl bg-white px-4 py-4 text-center text-[#1c1b1b] shadow-[0_12px_32px_rgba(0,0,0,0.18)]">
              <p className="text-[0.95rem] font-bold">{t("listing.closedTitle")}</p>
              <p className="mt-0.5 text-[0.7rem] text-[#5e5e5e]">{t("listing.closedOpens", { time: "11:00" })}</p>
              <p className="mt-2.5 rounded-full border border-[#ddd5cd] py-1.5 text-[0.7rem] font-bold">{t("listing.orderForLater")}</p>
              <p className="mt-1.5 text-[0.7rem] font-bold text-[#895100]">{t("listing.seeMenu")}</p>
            </div>
          </div>
        )}
        <div className={`w-[390px] origin-top-left scale-[0.662] text-[#1c1b1b] ${greyed ? "opacity-55 blur-[3px] grayscale-[0.6]" : ""}`}>
          <div
            className="relative h-[280px] bg-[linear-gradient(135deg,#3a2410,#ff9930)] bg-cover bg-center"
            style={data.cover ? { backgroundImage: `url("${data.cover}")` } : undefined}
          >
            <div className="absolute inset-0 bg-[linear-gradient(transparent_55%,rgba(252,249,248,0.8))]" />
            <Circle className="left-4">
              <path d="M19 12H5M11 6l-6 6 6 6" />
            </Circle>
            <Circle className="right-[76px]">
              <circle cx="11" cy="11" r="7" />
              <path d="M20 20l-4-4" />
            </Circle>
            <Circle className="right-5">
              <path d="M12 21s-7.5-4.6-9.3-9.2C1.4 8.4 3.7 5 7.2 5c2 0 3.4 1.1 4.8 2.8C13.4 6.1 14.8 5 16.8 5c3.5 0 5.8 3.4 4.5 6.8C19.5 16.4 12 21 12 21z" />
            </Circle>
          </div>
          <div className="mx-4 mt-4 rounded-3xl bg-white p-5 shadow-[0_8px_24px_rgba(60,40,20,0.10)]">
            <div className="flex items-start gap-3">
              {logo(48)}
              <div className="min-w-0">
                <p className="truncate text-[22px] font-medium leading-tight">
                  {data.name}
                  {badge && (
                    <span data-testid="preview-busy-badge" className="ml-1.5 inline-block rounded-full bg-[#fff1e2] px-2 py-0.5 align-middle text-xs font-bold text-[#895100]">
                      {t("listing.busyBadge", { minutes: 15 })}
                    </span>
                  )}
                </p>
                <p className="mt-1 text-[15px] text-[#5e5e5e]">{[data.cuisines.join(", "), data.district].filter(Boolean).join(" · ")}</p>
              </div>
            </div>
            <p className="mt-4 text-[15px] font-semibold">{facts.join(" · ")}</p>
            {data.offers.length > 0 && (
              <div className="mt-2.5 flex flex-wrap gap-2">
                {data.offers.slice(0, 2).map((offer) => (
                  <span key={offer} className="rounded-full bg-[#fff1e2] px-3 py-1.5 text-[13px] font-bold text-[#895100]">
                    {offer}
                  </span>
                ))}
              </div>
            )}
            {banner && (
              <p data-testid="preview-banner" className={`mt-3.5 rounded-[14px] px-3 py-2.5 text-sm font-semibold leading-snug ${banner.tone}`}>
                {banner.text}
              </p>
            )}
          </div>
          <div className="flex gap-10 border-b border-[#e7e1db] pl-12 pt-5 text-base">
            <span className="border-b-[3px] border-[#ff9930] pb-3 font-semibold text-[#ff9930]">{t("listing.previewMenu")}</span>
            <span className="pb-3">{t("listing.previewInfo")}</span>
          </div>
          {data.categories.length > 0 && (
            <div className="flex items-center gap-2.5 overflow-hidden whitespace-nowrap border-b border-[#e7e1db] py-3 pl-3.5">
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#1c1b1b" strokeWidth="2" className="flex-none">
                <path d="M4 7h16M4 12h16M4 17h16" />
              </svg>
              {data.categories.slice(0, 4).map((c, i) => (
                <span
                  key={c}
                  className={`rounded-full border px-[18px] py-2 text-base ${i === 0 ? "border-[#ff9930] bg-[#ff9930] font-bold" : "border-[#ddd5cd] bg-[#f3efec] font-medium"}`}
                >
                  {c}
                </span>
              ))}
            </div>
          )}
          {data.section && (
            <p className="mx-6 mb-3.5 mt-5 text-xl font-semibold">
              {data.section.name}
              <span className="ml-1.5 text-sm font-medium text-[#6b655f]">{data.section.count}</span>
            </p>
          )}
          {data.dishes.length === 0 && <p className="mx-6 mt-6 text-[15px] text-[#5e5e5e]">{t("listing.previewNoDishes")}</p>}
          {data.dishes.map((dish) => (
            <div key={dish.id} className="mx-6 mb-3.5 flex gap-3 rounded-[20px] bg-white py-4 pl-4 pr-2 shadow-[0_6px_18px_rgba(60,40,20,0.08)]">
              <div className="min-w-0 flex-1">
                <p className="text-base font-semibold">{dish.name}</p>
                {dish.description && <p className="mt-1.5 line-clamp-2 text-sm leading-snug text-[#5e5e5e]">{dish.description}</p>}
                <p className="mt-2.5 text-base font-bold text-[#ff9930]">{money(dish.price_centimes, data.currency)}</p>
              </div>
              <div
                className="relative flex h-[120px] w-[120px] flex-none items-center justify-center rounded-2xl bg-[#ff9930] bg-cover bg-center"
                style={dish.image ? { backgroundImage: `url("${dish.image}")` } : undefined}
              >
                {!dish.image && <span className="rounded-xl border-[3px] border-white">{logo(46)}</span>}
                <span className="absolute bottom-1.5 right-2.5 text-[28px] leading-none">+</span>
              </div>
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}

function Circle({ className, children }: { className: string; children: ReactNode }) {
  return (
    <span className={`absolute top-[58px] z-[1] flex h-11 w-11 items-center justify-center rounded-full bg-white/85 ${className}`}>
      <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="#1c1b1b" strokeWidth="2.1">
        {children}
      </svg>
    </span>
  );
}

/**
 * How the customer app shows the restaurant while closed or busy: two
 * styles each, drawn small, and the choice shows in the preview at once.
 */
export function StatusLookChoices({ saved }: { saved: StatusLook }) {
  const t = useT();
  const change = useListingDraft();
  const [closed, setClosed] = useState(saved.closed);
  const [busy, setBusy] = useState(saved.busy);

  const tile = (group: "closed" | "busy", value: string, current: string, pick: () => void, title: string, detail: string, art: ReactNode) => (
    <label
      key={value}
      className={`flex cursor-pointer items-center gap-3.5 rounded-2xl border-[1.5px] bg-surface p-3 focus-within:outline focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-ink ${
        current === value ? "border-brand shadow-[0_0_0_3px_rgba(255,153,48,0.18)]" : "border-line-strong"
      }`}
    >
      <input className="sr-only" type="radio" name={group} value={value} checked={current === value} onChange={pick} />
      <span aria-hidden="true" className="relative h-[4.75rem] w-16 flex-none overflow-hidden rounded-[10px] border border-line bg-[#fcf9f8]">
        <span className="block h-[1.9rem] bg-[linear-gradient(135deg,#3a2410,#ff9930)]" />
        {art}
      </span>
      <span className="min-w-0">
        <span className="flex items-center gap-2 text-sm font-bold text-ink">
          <span aria-hidden="true" className={`h-4 w-4 flex-none rounded-full ${current === value ? "border-[5px] border-brand" : "border-2 border-line-strong"}`} />
          {title}
        </span>
        <span className="mt-0.5 block text-xs text-ink-muted">{detail}</span>
      </span>
    </label>
  );
  const card = (extra: ReactNode) => (
    <span className="absolute inset-x-1 top-8 block rounded-md bg-white p-1.5 shadow-sm">
      <span className="block h-1 w-3/4 rounded bg-[#ddd5cd]" />
      {extra}
    </span>
  );

  return (
    <div className="space-y-4">
      <fieldset>
        <legend className="text-sm font-bold text-ink">{t("listing.whenClosed")}</legend>
        <div className="mt-2 grid gap-3 sm:grid-cols-2">
          {tile("closed", "banner", closed, () => { setClosed("banner"); change({ closed: "banner", focus: "closed" }); }, t("listing.look.banner"), t("listing.look.closedBannerDetail"),
            card(<span className="mt-1 block h-2 rounded bg-[#f3efec]" />))}
          {tile("closed", "greyed", closed, () => { setClosed("greyed"); change({ closed: "greyed", focus: "closed" }); }, t("listing.look.greyed"), t("listing.look.greyedDetail"),
            <>
              <span className="absolute inset-0 bg-white/55 backdrop-blur-[1px]" />
              <span className="absolute inset-x-3 top-7 block h-5 rounded-md bg-white shadow" />
            </>)}
        </div>
      </fieldset>
      <fieldset>
        <legend className="text-sm font-bold text-ink">{t("listing.whenBusy")}</legend>
        <div className="mt-2 grid gap-3 sm:grid-cols-2">
          {tile("busy", "banner", busy, () => { setBusy("banner"); change({ busy: "banner", focus: "busy" }); }, t("listing.look.banner"), t("listing.look.busyBannerDetail"),
            card(<span className="mt-1 block h-2 rounded bg-[#ffe2c2]" />))}
          {tile("busy", "badge", busy, () => { setBusy("badge"); change({ busy: "badge", focus: "busy" }); }, t("listing.look.badge"), t("listing.look.badgeDetail"),
            card(<span className="mt-1 block h-1.5 w-5 rounded bg-[#ffe2c2]" />))}
        </div>
      </fieldset>
    </div>
  );
}
