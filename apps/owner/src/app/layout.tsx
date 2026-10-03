import type { Metadata } from "next";

import "./globals.css";

export const metadata: Metadata = {
  title: "TastyLife — Restaurant portal",
  description: "Orders, menu and hours for a TastyLife restaurant.",
};

export default function RootLayout({ children }: { children: React.ReactNode }) {
  return (
    <html lang="en">
      <body className="min-h-screen bg-paper text-ink antialiased">{children}</body>
    </html>
  );
}
