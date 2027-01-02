import type { Metadata } from "next";

import { I18nProvider } from "@/components/i18n";
import { getLocale } from "@/lib/i18n/server";
import { THEME_SCRIPT } from "@/lib/theme";

import "./globals.css";

export const metadata: Metadata = {
  title: { default: "TastyLife Logistics", template: "%s · TastyLife Logistics" },
  description: "The portal for TastyLife's logistics partners.",
  robots: { index: false, follow: false },
};

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  const locale = await getLocale();

  return (
    // data-theme is set by the script before React starts (light unless dark was chosen).
    <html lang={locale} suppressHydrationWarning>
      <head>
        <script dangerouslySetInnerHTML={{ __html: THEME_SCRIPT }} />
      </head>
      <body>
        <I18nProvider locale={locale}>{children}</I18nProvider>
      </body>
    </html>
  );
}
