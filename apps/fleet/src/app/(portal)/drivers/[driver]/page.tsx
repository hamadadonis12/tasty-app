import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";

import { DriverProfileView } from "@/components/driver-profile";
import { api, ApiError } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";
import type { DriverProfile } from "@/lib/types";

export const metadata: Metadata = { title: "Driver" };

/** One driver on a page of their own (portal redesign, Dec 2026): opened from the Drivers list. */
export default async function DriverPage({ params }: { params: Promise<{ driver: string }> }) {
  const { driver } = await params;
  if (!/^[0-9a-f-]{36}$/i.test(driver)) notFound();
  const me = await currentFleet();
  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";

  let profile: DriverProfile;
  try {
    profile = await api<DriverProfile>(`/fleet/drivers/${driver}`);
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) notFound();
    throw error;
  }

  return (
    <div className="page flex flex-col gap-6">
      <nav aria-label={t("drivers.title")}>
        <Link href={`/drivers?driver=${profile.driver_id}`} className="text-[13px] text-ink-2 no-underline hover:text-strong">
          ← {t("drivers.allDrivers")}
        </Link>
      </nav>
      <div className="mx-auto flex w-full max-w-[720px] flex-col gap-5">
        <section className="card flex flex-col gap-5 p-6" aria-label={profile.name ?? t("drivers.title")}>
          <DriverProfileView profile={profile} t={t} locale={locale} tz={tz} />
        </section>
      </div>
    </div>
  );
}
