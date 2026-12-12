import Link from "next/link";

import { ChatLog } from "@/components/chat-log";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/** An order's chat, opened from the order page with a reason (audited). */
export default async function OrderChatPage({
  params,
  searchParams,
}: {
  params: Promise<{ order: string }>;
  searchParams: Promise<{ reason?: string }>;
}) {
  const { order } = await params;
  const { reason = "" } = await searchParams;
  const t = await getT();
  const locale = await getLocale();

  return (
    <>
      <Link href={`/orders/${order}`} className="text-sm underline">
        {t("ops.openOrder")}
      </Link>
      <ChatLog orderId={order} reason={reason.slice(0, 255)} t={t} locale={locale} />
    </>
  );
}
