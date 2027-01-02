import Link from "next/link";
import { redirect } from "next/navigation";

import { SignOutButton } from "@/components/sign-out-button";
import { TwoFactorDisable, TwoFactorSetup } from "@/components/two-factor-setup";
import { Card } from "@/components/ui";
import { getT } from "@/lib/i18n/server";
import { currentUser, requireSession } from "@/lib/session";

/**
 * Two-factor sign-in for the signed-in account.
 *
 * Outside the console shell on purpose: when two-factor is required, every
 * console page is closed to an administrator without it, and this page is the
 * one place they can still reach - to turn it on.
 */
export default async function SecurityPage() {
  await requireSession();
  const t = await getT();
  const user = await currentUser();
  const enabled = user?.two_factor_enabled === true;
  // Only the forced setup stays outside the console; everyone else manages
  // their sign-in from the console page.
  if (!(user?.two_factor_required && !enabled)) redirect("/account-security");

  return (
    <main className="mx-auto max-w-xl space-y-5 px-4 py-10">
      <div>
        <div className="flex items-center justify-between gap-3">
          <h1 className="text-2xl font-semibold">{t("security.title")}</h1>
          {/* A way out of the forced setup page too (audit NF-144). */}
          <SignOutButton />
        </div>
        {user?.two_factor_required && !enabled && (
          <p className="mt-2 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">{t("security.required")}</p>
        )}
      </div>

      <Card title={t("security.twoFactor")}>
        {enabled ? (
          <div className="space-y-4">
            <p className="font-medium text-green-800">{t("security.isOn")}</p>
            <TwoFactorDisable />
          </div>
        ) : (
          <TwoFactorSetup />
        )}
      </Card>

      {(enabled || !user?.two_factor_required) && (
        <Link href="/" className="text-sm underline">
          {t("security.back")}
        </Link>
      )}
    </main>
  );
}
