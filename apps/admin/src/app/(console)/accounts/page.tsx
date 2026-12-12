import Link from "next/link";

import { AccountActions } from "@/components/account-actions";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import type { Account } from "@/lib/types";
import { getT } from "@/lib/i18n/server";
import { currentUser } from "@/lib/session";
import { codeLabel } from "@/lib/labels";

export const dynamic = "force-dynamic";


/**
 * Find an account and stop it, restore it, sign it out everywhere or reset
 * its two-step login (audit NF-006) - without editing the database.
 */
export default async function AccountsPage({ searchParams }: { searchParams: Promise<{ q?: string }> }) {
  const t = await getT();
  const { q = "" } = await searchParams;
  const user = await currentUser();
  const term = q.trim();

  let accounts: Account[] = [];
  let failed: string | null = null;

  if (term.length >= 3) {
    try {
      accounts = await api<Account[]>(`/admin/accounts?search=${encodeURIComponent(term)}`);
    } catch (error) {
      failed = error instanceof ApiError ? error.message : t("common.unreachable");
    }
  }

  return (
    <>
      <h1 className="text-xl font-semibold">{t("nav.accounts")}</h1>

      <form method="get" className="flex gap-2">
        <input
          name="q"
          defaultValue={term}
          minLength={3}
          placeholder={t("accounts.search")}
          className="min-w-0 flex-1 rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
        />
        <button type="submit" className="rounded-xl bg-primary px-4 py-2 text-sm font-semibold text-on-primary">
          {t("accounts.find")}
        </button>
      </form>

      {failed !== null && <LoadFailure what={t("nav.accounts")} detail={failed} />}

      {term.length >= 3 && failed === null && (
        <Card>
          {accounts.length === 0 ? (
            <Empty title={t("accounts.none")} />
          ) : (
            <>
            {accounts.some((account) => account.contact_masked) && <p className="text-xs text-black/65">{t("accounts.masked")}</p>}
            <ul className="divide-y divide-black/10">
              {accounts.map((account) => (
                <li key={account.id} className="py-3">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">{account.name}</span>
                    <span className="text-sm text-black/65">
                      {account.email ??
                        (account.contact_email
                          ? `${account.contact_email} (${t("drivers.contact_email_unverified")})`
                          : (account.phone ?? "—"))}
                    </span>
                    {account.role && <Pill>{codeLabel(t, "role", account.role)}</Pill>}
                    {account.deleted ? (
                      <Pill>{t("accounts.deleted")}</Pill>
                    ) : (
                      account.suspended && <Pill tone="bad">{t("accounts.suspended")}</Pill>
                    )}
                    {account.two_factor_enabled && <Pill tone="good">2FA</Pill>}
                    <span className="text-xs text-black/65">{t("accounts.sessions", { count: account.live_sessions })}</span>
                  </div>
                  {/* A deleted account takes no action (NF-166); the API refuses them too. */}
                  {account.deleted ? (
                    <p className="mt-1 text-xs text-black/65">{t("accounts.deletedDetail")}</p>
                  ) : (
                    account.id !== user?.id && <AccountActions userId={account.id} suspended={account.suspended} />
                  )}
                </li>
              ))}
            </ul>
            </>
          )}
        </Card>
      )}

      {/* Administrators are invited with their roles and cities on the Team page (tracker B1). */}
      {user?.permissions.includes("admin.administrator.manage") && (
        <Card title={t("accounts.addAdmin")}>
          <p className="text-sm">
            {t("accounts.addAdminOnTeam")}{" "}
            <Link href="/team" className="font-medium text-primary underline">
              {t("accounts.openTeam")}
            </Link>
          </p>
        </Card>
      )}
    </>
  );
}
