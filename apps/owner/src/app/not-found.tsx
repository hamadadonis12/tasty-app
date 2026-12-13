import Link from "next/link";

import { getT } from "@/lib/i18n/server";

export default async function NotFound() {
  const t = await getT();

  return (
    <main className="mx-auto flex w-full flex-1 max-w-md flex-col justify-center gap-3 px-6">
      <h1 className="text-xl font-semibold">{t("page.notFound")}</h1>
      <Link href="/" className="text-sm underline">
        {t("page.home")}
      </Link>
    </main>
  );
}
