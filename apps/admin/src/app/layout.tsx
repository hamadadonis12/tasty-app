import type { Metadata } from "next";

import "./globals.css";

export const metadata: Metadata = {
  title: "TastyLife — Admin console",
  description: "Dispatch, drivers, restaurants and the audit trail.",
};

export default function RootLayout({ children }: { children: React.ReactNode }) {
  return (
    <html lang="en">
      <body className="min-h-screen bg-paper text-ink antialiased">{children}</body>
    </html>
  );
}
