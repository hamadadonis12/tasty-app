"use client";

import Link from "next/link";
import { useSyncExternalStore } from "react";

import { NotificationMenu } from "@/components/menus";
import { useT } from "@/components/i18n-provider";
import { money } from "@/lib/format";
import { readPending, readPendingOnServer, subscribePending } from "@/lib/pending-store";

/** The bell: the orders waiting to be accepted, from the live alerts. */
export function OwnerNotifications() {
  const t = useT();
  const pending = useSyncExternalStore(subscribePending, readPending, readPendingOnServer);

  return (
    <NotificationMenu
      notices={pending.slice(0, 8).map((order) => ({
        href: `/orders/${order.id}`,
        tone: "attention" as const,
        text: order.reference,
        detail: t("shell.noticeDetail", { items: t("common.items", { count: order.item_count }), total: money(order.total_centimes, order.currency) }),
      }))}
      footer={
        <Link href="/orders?status=live" className="flex min-h-10 items-center rounded-control px-2 text-sm font-medium hover:bg-muted">
          {pending.length > 0 ? t("shell.newOrders", { count: pending.length }) : t("shell.seeAllOrders")}
        </Link>
      }
    />
  );
}
