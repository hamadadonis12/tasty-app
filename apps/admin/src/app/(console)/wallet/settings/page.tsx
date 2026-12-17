import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Card } from "@/components/ui";
import { WalletSettingsForm } from "@/components/wallet-forms";
import { ApiError, api } from "@/lib/api";
import { getT } from "@/lib/i18n/server";
import type { WalletSettingsPage } from "@/lib/wallet-types";

export const dynamic = "force-dynamic";

/**
 * The wallet's switches and limits (docs/ops/wallet.md). The licence notice
 * comes first and cannot be missed: in the DRC, holding customer money and
 * letting them send it to each other needs an e-money licence or a licensed
 * partner.
 */
export default async function WalletSettingsPage() {
  const t = await getT();

  let data: WalletSettingsPage;
  try {
    data = await api<WalletSettingsPage>("/admin/wallet/settings");
  } catch (error) {
    return <LoadFailure what={t("wallet.settings.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader
        title={t("wallet.settings.title")}
        breadcrumbs={[{ label: t("ops.finance"), href: "/finance" }, { label: t("wallet.title"), href: "/wallet" }]}
      />

      <div role="note" className="rounded-xl border border-amber-300 border-l-4 border-l-amber-600 bg-amber-50 p-4 text-sm text-amber-950">
        <p className="font-semibold">{t("wallet.licence.title")}</p>
        <p className="mt-1">{t("wallet.licence.body")}</p>
      </div>

      <Card title={t("wallet.settings.title")} description={data.money_held ? t("wallet.settings.moneyHeld") : undefined}>
        <WalletSettingsForm settings={data.settings} />
      </Card>
    </>
  );
}
