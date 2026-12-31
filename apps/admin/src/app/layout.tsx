import type { Metadata } from "next";

import { EnvironmentBanner } from "@/components/environment-banner";
import { I18nProvider } from "@/components/i18n-provider";
import { getLocale } from "@/lib/i18n/server";
import { THEME_SCRIPT } from "@/lib/theme";

import "./globals.css";
import { ImageFallback } from "@/components/image-fallback";

export const metadata: Metadata = {
  title: "TastyLife Admin",
  description: "Dispatch, drivers, restaurants and the audit trail.",
};

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  const locale = await getLocale();

  return (
    // data-theme is set by the script before React starts (light or dark).
    <html lang={locale} suppressHydrationWarning>
      <head>
        <script dangerouslySetInnerHTML={{ __html: THEME_SCRIPT }} />
      </head>
      <body className="min-h-screen bg-paper text-ink antialiased">
        <ImageFallback />
        <EnvironmentBanner />
        <I18nProvider locale={locale}>{children}</I18nProvider>
      </body>
    </html>
  );
}
