import { ChangePasswordForm } from "@/components/change-password-form";
import { TwoFactorSettings } from "@/components/two-factor-settings";
import { Card, ErrorPanel, PageHeader } from "@/components/ui";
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
    // Left-aligned in two columns like every other page (it was a narrow
    // column in the middle of the screen).
    <div className="space-y-4">
      <PageHeader title={t("account.title")} detail={t("account.signedInAs", { name: me.user.name, email: me.user.email })} />

      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Card title={t("account.changePassword")}>
          <ChangePasswordForm />
        </Card>

        <Card title={t("account.twoStep")}>
          <TwoFactorSettings enabled={me.user.two_factor_enabled === true} />
        </Card>
      </div>
    </div>
  );
}
