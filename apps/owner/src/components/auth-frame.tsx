import type { Translator } from "@/lib/i18n/translate";

/**
 * The frame for the pages before sign-in (sign in, two-step code, forgotten
 * and new password, applying), portal redesign Dec 2026: a full-screen
 * picture of Kinshasa at night with delivery routes lit up, what the portal
 * is for on the left, and the form on a white card. On a phone, only the card.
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
  /** Words beside the form on a wide screen. */
  aside: { heading: string; detail: string; ticketItems: [string, string]; ticketButton: string };
  wide?: boolean;
}) {
  return (
    <div className="relative flex w-full flex-1 flex-col overflow-hidden bg-[#0f0c0a] lg:flex-row lg:items-center">
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <img src="/brand/sign-in.jpg" alt="" aria-hidden="true" className="absolute inset-0 h-full w-full object-cover" />
      <div aria-hidden="true" className="absolute inset-0 bg-[linear-gradient(90deg,rgb(15_12_10_/_0.92)_0%,rgb(15_12_10_/_0.55)_55%,rgb(15_12_10_/_0.35)_100%)]" />

      <section aria-hidden="true" className="relative hidden flex-1 flex-col justify-center px-14 py-12 text-white lg:flex">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src="/brand/logo-light.png" alt="" width={68} height={56} className="h-14 w-[68px]" />
        <p className="mt-10 max-w-md text-[2.75rem] font-extrabold leading-[1.05] tracking-[-0.03em]">{aside.heading}</p>
        <p className="mt-4 max-w-md text-base text-white/75">{aside.detail}</p>
      </section>

      <main className="relative flex flex-1 flex-col justify-center px-4 py-10 sm:px-8 lg:flex-none lg:pr-16">
        <div className={`mx-auto w-full rounded-[24px] bg-surface p-7 shadow-[0_30px_80px_rgb(0_0_0_/_0.35)] sm:p-9 ${wide ? "max-w-2xl" : "max-w-[28rem]"}`}>
          <p className="mb-6 flex items-center gap-2 lg:hidden">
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
