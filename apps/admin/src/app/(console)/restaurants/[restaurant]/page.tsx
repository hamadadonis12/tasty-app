import { codeLabel } from "@/lib/labels";

import { ActionForm } from "@/components/action-form";
import { OwnerInvite } from "@/components/owner-invite";
import { PageHeader, SummaryCard } from "@/components/page";
import { RestaurantPictures } from "@/components/restaurant-pictures";
import { RestaurantStatusForm } from "@/components/restaurant-status";
import { Tabs } from "@/components/tabs";
import { Card, Empty, Pill, Table, Who } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, shortDateTime } from "@/lib/api";
import type { Restaurant } from "@/lib/types";
import type { RestaurantPictures as Pictures } from "@/lib/ad-types";
import { getLocale, getT } from "@/lib/i18n/server";
import { resendInvitation } from "@/lib/invitation-actions";
import { setBranchAutoAccept } from "@/lib/review-actions";

export const dynamic = "force-dynamic";

/**
 * One restaurant: its key facts at the top, then tabs for branches
 * (including TastyLife's say on accepting orders by itself), people, setup,
 * pictures, and the status and owner-invitation forms.
 */
export default async function RestaurantPage({
  params,
}: {
  params: Promise<{ restaurant: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const { restaurant: id } = await params;

  let restaurant: Restaurant;
  let pictures: Pictures | null = null;

  try {
    restaurant = await api<Restaurant>(`/admin/restaurants/${id}`);
    // The pictures are a side panel: if they cannot load, the rest of the page still works.
    pictures = await api<Pictures>(`/admin/restaurants/${id}/images`).catch(() => null);
  } catch (error) {
    return (
      <>
        <PageHeader title={t("src_layout.restaurants")} breadcrumbs={[{ label: t("src_layout.restaurants"), href: "/restaurants" }]} />
        <LoadFailure
          what={t("src_restaurants_restaurant_page.this_restaurant")}
          detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
        />
      </>
    );
  }

  const openBranches = restaurant.branches.filter((b) => b.is_open).length;
  const setupDone = restaurant.setup ? restaurant.setup.steps.filter((s) => s.done).length : null;

  return (
    <>
      <PageHeader
        title={restaurant.name}
        breadcrumbs={[{ label: t("src_layout.restaurants"), href: "/restaurants" }]}
        badges={<Pill tone={restaurant.status === "active" ? "good" : restaurant.status === "pending" ? "warn" : "bad"}>{codeLabel(t, "restaurantStatusName", restaurant.status)}</Pill>}
      />

      {/* The second step after an approved application (staging report, finding 9). */}
      {restaurant.status === "pending" && (
        <div role="note" className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          <p className="font-medium">{t("restaurant.pendingTitle")}</p>
          <p className="mt-1">
            {restaurant.setup?.submitted_at
              ? t("restaurant.pendingAsked")
              : restaurant.branches.length === 0
                ? t("restaurant.pendingNoBranch")
                : t("restaurant.pendingSetup")}
          </p>
        </div>
      )}

      <SummaryCard
        items={[
          { label: t("restaurant.orderable"), value: restaurant.is_orderable ? t("src_restaurants_page.yes") : t("src_restaurants_page.no") },
          { label: t("src_restaurants_page.branches"), value: String(restaurant.branches.length), hint: t("restaurant.openNow", { count: openBranches }) },
          { label: t("src_restaurants_restaurant_page.people"), value: String(restaurant.members.length) },
          {
            label: t("setup.title"),
            value: restaurant.setup && setupDone !== null ? `${setupDone} / ${restaurant.setup.steps.length}` : null,
            hint: restaurant.setup?.submitted_at ? t("setup.submitted") : undefined,
          },
        ]}
        footer={restaurant.status_reason ? <p className="text-sm text-black/65">{restaurant.status_reason}</p> : undefined}
      />

      <Tabs
        label={t("page.tabs")}
        items={[
          {
            id: "branches",
            label: t("src_restaurants_page.branches"),
            count: restaurant.branches.length,
            content: (
              <>
                <Card title={t("src_restaurants_page.branches")}>
                  {restaurant.branches.length === 0 ? (
                    <Empty title={t("autoAccept.noBranches")} />
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="pr-3">{t("src_restaurants_restaurant_page.branch")}</th>
                          <th className="pr-3">{t("src_restaurants_restaurant_page.address")}</th>
                          <th className="pr-3">{t("src_restaurants_restaurant_page.open_now")}</th>
                          <th className="pr-3">{t("src_drivers_driver_page.dispatch_cell")}</th>
                        </tr>
                      }
                    >
                      {restaurant.branches.map((branch) => (
                        <tr key={branch.id}>
                          <td className="py-2 pr-3 font-medium">{branch.name}</td>
                          <td className="py-2 pr-3 text-black/70">{branch.address ?? "—"}</td>
                          <td className="py-2 pr-3">
                            <Pill tone={branch.is_open ? "good" : "neutral"}>{branch.is_open ? t("src_restaurants_page.yes") : t("src_restaurants_page.no")}</Pill>
                          </td>
                          <td className="py-2 pr-3 text-black/60">{branch.h3_cell ?? "—"}</td>
                        </tr>
                      ))}
                    </Table>
                  )}
                </Card>

                {restaurant.branches.length > 0 && (
                  <Card title={t("autoAccept.title")} description={t("autoAccept.description")}>
                    <ul className="divide-y divide-line" data-testid="auto-accept">
                      {restaurant.branches.map((branch) => {
                        const a = branch.auto_accept;
                        return (
                          <li key={branch.id} className="grid gap-3 py-4 first:pt-0 last:pb-0 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                            <div className="text-sm">
                              <p className="font-medium">{branch.name}</p>
                              {a && (
                                <p className="mt-1 flex flex-wrap items-center gap-2 text-xs text-black/60">
                                  <span>{t("autoAccept.now")}</span>
                                  <Pill tone={a.enabled ? "good" : "neutral"}>{a.enabled ? t("autoAccept.on") : t("autoAccept.off")}</Pill>
                                  <span>
                                    · {t("autoAccept.decidedBy")} {a.override === null ? t("autoAccept.byOwner") : t("autoAccept.byTastyLife")}
                                  </span>
                                  <span>
                                    · {t("autoAccept.ownerChoice")}: {a.owner_choice ? t("autoAccept.on") : t("autoAccept.off")}
                                  </span>
                                </p>
                              )}
                              {a?.note && <p className="mt-1 text-xs text-black/60">“{a.note}”</p>}
                            </div>
                            <ActionForm action={setBranchAutoAccept} submitLabel={t("autoAccept.save")} className="flex flex-wrap items-end gap-2 text-sm">
                              <input type="hidden" name="branch" value={branch.id} />
                              <input type="hidden" name="restaurant" value={restaurant.id} />
                              <label className="flex flex-col gap-1 text-xs text-black/60">
                                {t("autoAccept.choice")}
                                <select name="override" defaultValue={a?.override ?? "owner"} className="min-h-9 rounded-lg border px-2 text-sm text-ink">
                                  <option value="owner">{t("autoAccept.choiceOwner")}</option>
                                  <option value="on">{t("autoAccept.choiceOn")}</option>
                                  <option value="off">{t("autoAccept.choiceOff")}</option>
                                </select>
                              </label>
                              <label className="flex min-w-56 flex-1 flex-col gap-1 text-xs text-black/60">
                                {t("autoAccept.note")}
                                <input name="note" maxLength={255} defaultValue={a?.note ?? ""} className="min-h-9 rounded-lg border px-2.5 text-sm text-ink" />
                              </label>
                            </ActionForm>
                          </li>
                        );
                      })}
                    </ul>
                  </Card>
                )}
              </>
            ),
          },
          {
            id: "people",
            label: t("src_restaurants_restaurant_page.people"),
            count: restaurant.members.length,
            content: (
              <>
                <Card title={t("src_restaurants_restaurant_page.people")}>
                  {restaurant.members.length === 0 ? (
                    <Empty title={t("src_restaurants_restaurant_page.nobody_can_sign_in_to_the_owner_portal_f")} />
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="pr-3">{t("src_c_owner_invite.name")}</th>
                          <th className="pr-3">{t("src_c_owner_invite.email")}</th>
                          <th className="pr-3">{t("src_restaurants_restaurant_page.role")}</th>
                          <th className="pr-3">{t("invite.column")}</th>
                        </tr>
                      }
                    >
                      {restaurant.members.map((member) => (
                        <tr key={member.email} className="align-top">
                          <td className="py-2 pr-3"><Who name={member.name} size={30} /></td>
                          <td className="py-2 pr-3 text-black/70">{member.email}</td>
                          <td className="py-2 pr-3">
                            {codeLabel(t, "role", member.role)}
                            {member.suspended && <span className="block text-xs text-red-800">{t("src_page.suspended")}</span>}
                          </td>
                          <td className="py-2 pr-3">
                            {member.has_signed_in ? (
                              <span className="text-xs text-black/60">{t("invite.signedIn")}</span>
                            ) : (
                              <>
                                <span className="block text-xs text-black/60">
                                  {member.invitation_sent_at === null
                                    ? t("invite.neverSent")
                                    : member.invitation_expired
                                      ? t("invite.expired", { when: shortDateTime(member.invitation_sent_at, locale) })
                                      : t("invite.waiting", { when: shortDateTime(member.invitation_sent_at, locale) })}
                                </span>
                                {!member.suspended && (
                                  <ActionForm action={resendInvitation} submitLabel={t("invite.resend")} tone="quiet" className="mt-1 flex flex-wrap items-center gap-2 text-sm">
                                    <input type="hidden" name="user" value={member.user_id} />
                                    <input type="hidden" name="name" value={member.name} />
                                    <input type="hidden" name="back" value={`/restaurants/${restaurant.id}`} />
                                  </ActionForm>
                                )}
                              </>
                            )}
                          </td>
                        </tr>
                      ))}
                    </Table>
                  )}
                </Card>
                <OwnerInvite restaurantId={restaurant.id} restaurantName={restaurant.name} />
              </>
            ),
          },
          ...(restaurant.setup
            ? [
                {
                  id: "setup",
                  label: t("setup.title"),
                  content: (
                    <Card title={t("setup.title")}>
                      <ul className="space-y-1 text-sm">
                        {restaurant.setup.steps.map((step) => (
                          <li key={step.key} className="flex items-center gap-2">
                            <Pill tone={step.done ? "good" : "warn"}>{step.done ? t("setup.done") : t("setup.todo")}</Pill>
                            {t(`setup.step.${step.key}`)}
                          </li>
                        ))}
                      </ul>
                      <p className="mt-3 text-sm text-black/65">
                        {restaurant.setup.submitted_at ? t("setup.submitted") : restaurant.setup.ready ? t("setup.readyNotAsked") : t("setup.notReady")}
                      </p>
                    </Card>
                  ),
                },
              ]
            : []),
          ...(pictures ? [{ id: "pictures", label: t("pictures.title"), content: <RestaurantPictures pictures={pictures} t={t} /> }] : []),
          {
            id: "status",
            label: t("src_c_restaurant_status.status"),
            content: <RestaurantStatusForm restaurantId={restaurant.id} current={restaurant.status} allowed={restaurant.allowed_statuses} />,
          },
        ]}
      />
    </>
  );
}
