import type { Metadata } from "next";

import { EnvironmentBanner } from "@/components/environment-banner";
import { I18nProvider } from "@/components/i18n-provider";
import { getLocale } from "@/lib/i18n/server";

import "@fontsource-variable/instrument-sans";
import "@fontsource-variable/bricolage-grotesque";

import "./globals.css";

export const metadata: Metadata = {
  title: "TastyLife Restaurant Portal",
  description: "Orders, menu and hours for a TastyLife restaurant.",
};

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  const locale = await getLocale();

  return (
    <html lang={locale}>
      {/* A column the height of the window: the staging band takes its own
          height and the page fills what is left, so a short page such as
          sign-in no longer scrolls by the band's height (staging report,
          item 18). */}
      <body className="flex min-h-dvh flex-col bg-paper print:block text-ink antialiased">
        <EnvironmentBanner />
        <I18nProvider locale={locale}>{children}</I18nProvider>
      </body>
    </html>
  );
}
