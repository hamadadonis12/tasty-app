import type { Metadata } from "next";

import { I18nProvider } from "@/components/i18n";
import { getLocale } from "@/lib/i18n/server";

import "./globals.css";

export const metadata: Metadata = {
  title: { default: "TastyLife Fleet", template: "%s · TastyLife Fleet" },
  description: "The portal for TastyLife's logistics partners.",
  robots: { index: false, follow: false },
};

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  const locale = await getLocale();

  return (
    <html lang={locale}>
      <body>
        <I18nProvider locale={locale}>{children}</I18nProvider>
      </body>
    </html>
  );
}
