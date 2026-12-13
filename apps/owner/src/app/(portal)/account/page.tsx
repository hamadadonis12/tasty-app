import { ChangePasswordForm } from "@/components/change-password-form";
import { TwoFactorSettings } from "@/components/two-factor-settings";
import { Card, ErrorPanel } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { getT } from "@/lib/i18n/server";

type Me = { user: { name: string; email: string; two_factor_enabled?: boolean } };

/**
 * The signed-in person's own account (tracker G-69): two-step sign-in on and
 * off. Open to everyone signed in to the portal - owners and staff alike
 * protect their own sign-in.
 */
export default async function AccountPage() {
  const t = await getT();

  let me: Me;
  try {
    me = await api<Me>("/auth/me");
  } catch (error) {
    return (
      <ErrorPanel
        title={t("account.loadFailed")}
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
      />
    );
  }

  return (
    <div className="mx-auto max-w-xl space-y-4">
      <div>
        <h1 className="text-2xl font-semibold">{t("account.title")}</h1>
        <p className="mt-1 text-sm text-black/65">
          {t("account.signedInAs", { name: me.user.name, email: me.user.email })}
        </p>
      </div>

      <Card title={t("account.changePassword")}>
        <ChangePasswordForm />
      </Card>

      <Card title={t("account.twoStep")}>
        <TwoFactorSettings enabled={me.user.two_factor_enabled === true} />
      </Card>
    </div>
  );
}
