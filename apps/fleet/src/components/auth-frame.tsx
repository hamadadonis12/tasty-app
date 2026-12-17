import type { Translate } from "@/lib/i18n/messages";

/**
 * The sign-in pages' frame: the form on the left, and on the right a quiet
 * picture of what the portal is for (a few drivers moving on a dark map),
 * drawn in CSS so it costs nothing to load.
 */
export function AuthFrame({ title, intro, t, children }: { title: string; intro: string; t: Translate; children: React.ReactNode }) {
  return (
    <main className="grid min-h-screen lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
      <div className="flex items-center justify-center px-6 py-12">
        <div className="w-full max-w-[400px]">
          <div className="mb-10 flex items-center gap-2.5">
            <div className="display flex h-[38px] w-[38px] items-center justify-center rounded-[11px] bg-saffron text-[19px] text-ground">T</div>
            <div className="display text-[18px] text-strong">{t("brand.name")}</div>
          </div>
          <h1 className="display m-0 text-[32px] leading-tight text-strong">{title}</h1>
          <p className="mt-2 mb-8 text-[15px] leading-relaxed text-ink-2">{intro}</p>
          {children}
        </div>
      </div>
      <div className="theme-dark relative hidden overflow-hidden border-l border-line bg-[#0e1a22] lg:block" aria-hidden="true">
        <svg viewBox="0 0 600 800" preserveAspectRatio="xMidYMid slice" className="absolute inset-0 h-full w-full">
          <path d="M-20 120 C 120 60, 260 170, 420 120 S 620 40, 640 90 L 640 -20 L -20 -20 Z" fill="#0B2633" />
          <g stroke="#17262F" strokeWidth="1.2" fill="none">
            {Array.from({ length: 18 }, (_, i) => (
              <path key={`h${i}`} d={`M-20 ${160 + i * 40} L 640 ${120 + i * 40}`} />
            ))}
            {Array.from({ length: 16 }, (_, i) => (
              <path key={`v${i}`} d={`M${i * 42} 140 L ${i * 42 + 60} 820`} />
            ))}
          </g>
          <path d="M-20 700 C 160 560, 300 480, 460 450 S 600 400, 640 380" stroke="var(--bar)" strokeWidth="9" fill="none" strokeLinecap="round" />
          <path d="M150 260 L 210 340 L 330 380 L 450 430" stroke="#FF9930" strokeWidth="8" opacity=".3" fill="none" strokeLinecap="round" />
          <path d="M150 260 L 210 340 L 330 380 L 450 430" stroke="#FF9930" strokeWidth="3" fill="none" strokeLinecap="round" />
          <path d="M260 520 L 340 490 L 390 560 L 480 610" stroke="#4CC9A0" strokeWidth="3" fill="none" strokeLinecap="round" />
          <rect x="138" y="248" width="24" height="24" rx="7" fill="#FF9930" />
          <circle cx="330" cy="380" r="16" fill="#FF9930" />
          <circle cx="330" cy="380" r="26" fill="#FF9930" opacity=".16" />
          <circle cx="450" cy="430" r="8" fill="#0E1A22" stroke="#FF9930" strokeWidth="3" />
          <circle cx="390" cy="560" r="13" fill="#4CC9A0" />
          <circle cx="120" cy="470" r="7" fill="#F5A524" />
        </svg>
        <div className="glass absolute right-10 bottom-10 left-10 p-6">
          <p className="display m-0 text-[22px] text-white">{t("login.asideTitle")}</p>
          <p className="mt-2 mb-0 text-[14px] leading-relaxed text-ink-2">{t("login.asideBody")}</p>
        </div>
      </div>
    </main>
  );
}
