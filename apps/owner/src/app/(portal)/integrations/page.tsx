import { ApiError, api } from "@/lib/api";
import { Card, Empty, ErrorPanel, ReadOnlyNotice } from "@/components/ui";
import { IntegrationPanel } from "@/components/integration-panel";
import type { PosIntegration } from "@/lib/integration-types";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/**
 * Integrations: the branch's POS (docs/integrations/pos-api.md).
 *
 * TastyLife sets the connection up with the POS company; the restaurant
 * switches it on here, gives the POS the location id and an API key, enters
 * the POS's webhook address, chooses which events to send, tests it, and
 * reads the delivery log.
 */
export default async function IntegrationsPage() {
  const t = await getT();
  const locale = await getLocale();
  const permissions = await myPermissions();

  if (permissions !== null && !permissions.includes("owner.staff.manage")) {
    return <ErrorPanel title={t("integrations.title")} detail={t("integrations.notAllowed")} />;
  }

  const branch = await selectedBranch(await ownedRestaurants());

  if (branch.isAll || branch.id === "") {
    return (
      <>
        <h1 className="text-xl font-semibold">{t("integrations.title")}</h1>
        {branch.isAll && <ReadOnlyNotice text={t("common.readOnlyNotice")} />}
        <Empty title={t("common.chooseBranch")} detail={t("integrations.chooseBranch")} />
      </>
    );
  }

  let data: PosIntegration;

  try {
    data = await api<PosIntegration>(`/owner/branches/${branch.id}/integration`);
  } catch (error) {
    return <ErrorPanel title={t("integrations.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  return (
    <>
      <h1 className="text-xl font-semibold">{t("integrations.title")}</h1>
      <p className="text-sm text-black/65">{t("integrations.intro")}</p>
      {data.connection === null ? (
        <Card title={t("integrations.pos")}>
          <Empty title={t("integrations.none")} detail={t("integrations.noneDetail")} />
        </Card>
      ) : (
        <IntegrationPanel branchId={branch.id} data={data} locale={locale} />
      )}
    </>
  );
}
