import type { Translator } from "@/lib/i18n/translate";

/**
 * The frame for the pages before sign-in (sign in, two-step code, forgotten
 * and new password, applying): the form on paper, and on a wide screen the
 * counter beside it with two tickets on the rail - the portal's one picture
 * of itself. The tickets are decoration and hidden from screen readers.
 */
export function AuthFrame({
  title,
  intro,
  children,
  aside,
  wide = false,
}: {
  title: React.ReactNode;
  intro?: React.ReactNode;
  children: React.ReactNode;
  /** Words under the tickets on a wide screen. */
  aside: { heading: string; detail: string; ticketItems: [string, string]; ticketButton: string };
  wide?: boolean;
}) {
  return (
    <div className="flex w-full flex-1 flex-col lg:flex-row">
      <section aria-hidden="true" className="hidden flex-col justify-between relative overflow-hidden bg-[#1f1a14] bg-[radial-gradient(circle_at_30%_25%,rgb(255_153_48_/_0.4),transparent_55%)] px-12 py-10 text-[#f7f4f0] lg:flex lg:w-[44%] xl:w-[40%]">
        <p className="flex items-center gap-2 font-display text-xl font-semibold">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/brand/logo-light.png" alt="" width={58} height={48} className="h-12 w-[58px]" />
        </p>
        <div>
          <div className="h-1 rounded-full bg-[#f7f4f0]/25" />
          <div className="mt-4 flex gap-4">
            <FakeTicket number="TL-8812" time="1:42" items={aside.ticketItems} button={aside.ticketButton} />
            <div className="hidden xl:block xl:flex-1">
              <FakeTicket number="TL-8806" time="9:15" items={[aside.ticketItems[1], aside.ticketItems[0]]} button="" dim />
            </div>
          </div>
          <p className="mt-10 max-w-sm font-display text-[1.75rem] font-semibold leading-tight">{aside.heading}</p>
          <p className="mt-2 max-w-sm text-[0.9375rem] text-[#f7f4f0]/70">{aside.detail}</p>
        </div>
        <span />
      </section>

      <main className="flex flex-1 flex-col justify-center px-4 py-10 sm:px-8">
        <div className={`mx-auto w-full ${wide ? "max-w-2xl" : "max-w-[26rem]"}`}>
          <p className="mb-8 flex items-center gap-2 font-display text-lg font-semibold lg:hidden">
            {/* eslint-disable-next-line @next/next/no-img-element */}
            <img src="/brand/logo.png" alt="" width={48} height={40} className="h-10 w-12 dark:hidden" />
            {/* eslint-disable-next-line @next/next/no-img-element */}
            <img src="/brand/logo-light.png" alt="" width={48} height={40} className="hidden h-10 w-12 dark:block" />
          </p>
          <h1 className="tl-title">{title}</h1>
          {intro && <p className="mt-1.5 text-[0.9375rem] text-ink-muted">{intro}</p>}
          <div className="mt-8">{children}</div>
        </div>
      </main>
    </div>
  );
}

function FakeTicket({ number, time, items, button, dim = false }: { number: string; time: string; items: [string, string]; button: string; dim?: boolean }) {
  return (
    <div className={`tl-ticket w-60 px-4 pb-4 pt-5 text-ink ${dim ? "opacity-60" : ""}`}>
      <div className="flex items-start justify-between">
        <span className="font-display text-xl font-semibold">{number}</span>
        <span className="font-display text-2xl font-semibold tabular-nums">{time}</span>
      </div>
      <div className="my-3 border-t border-dashed border-line-strong" />
      <p className="text-sm">
        <span className="mr-2 font-semibold">2 ×</span>
        {items[0]}
      </p>
      <p className="mt-1 text-sm">
        <span className="mr-2 font-semibold">1 ×</span>
        {items[1]}
      </p>
      {button && <p className="mt-4 rounded-control bg-brand py-2.5 text-center text-sm font-semibold text-on-primary">{button}</p>}
    </div>
  );
}

/** The form controls of the pages before sign-in. */
export const AUTH_INPUT = "min-h-11 w-full rounded-control border px-3 text-base";
export const AUTH_BUTTON =
  "inline-flex min-h-11 w-full items-center justify-center rounded-control bg-primary px-4 text-base font-semibold text-on-primary disabled:opacity-60";

/** The words beside the tickets, in the reader's language. */
export function authAside(t: Translator) {
  return {
    heading: t("auth.asideHeading"),
    detail: t("auth.asideDetail"),
    ticketItems: [t("auth.ticketItemOne"), t("auth.ticketItemTwo")] as [string, string],
    ticketButton: t("pass.accept", { minutes: 15 }),
  };
}
