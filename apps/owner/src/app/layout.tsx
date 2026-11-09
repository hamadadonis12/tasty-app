import type { Metadata } from "next";

import { I18nProvider } from "@/components/i18n-provider";
import { getLocale } from "@/lib/i18n/server";

import "./globals.css";

export const metadata: Metadata = {
  title: "TastyLife — Restaurant portal",
  description: "Orders, menu and hours for a TastyLife restaurant.",
};

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  const locale = await getLocale();

  return (
    <html lang={locale}>
      <body className="min-h-screen bg-paper text-ink antialiased">
        <I18nProvider locale={locale}>{children}</I18nProvider>
      </body>
    </html>
  );
}
