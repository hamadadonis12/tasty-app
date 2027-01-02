import { redirect } from "next/navigation";

import { SignOutButton } from "@/components/sign-out-button";
import { TwoFactorDisable, TwoFactorSetup } from "@/components/two-factor-setup";
import { Card } from "@/components/ui";
import { PageHeader } from "@/components/page";
import { getT } from "@/lib/i18n/server";
import { currentUser, requireSession } from "@/lib/session";

/**
 * Your own sign-in security, inside the console like every other page.
 *
 * The bare /security page stays only for the one case that needs it: an
 * administrator who must turn on two-factor before any console page opens.
 */
export default async function AccountSecurityPage() {
  await requireSession();
  const t = await getT();
  const user = await currentUser();
  const enabled = user?.two_factor_enabled === true;
  if (user?.two_factor_required && !enabled) redirect("/security");

  return (
    <div className="space-y-5">
      <PageHeader title={t("security.title")} actions={<SignOutButton />} />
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
    </div>
  );
}
