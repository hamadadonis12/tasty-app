import { KitchenTicket } from "@/components/kitchen-ticket";
import { ticketQr } from "@/lib/ticket-qr";
import { ApiError, api } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { requireSession } from "@/lib/session";
import type { OrderDetail } from "@/lib/types";

export const dynamic = "force-dynamic";

/**
 * One order's kitchen ticket and nothing else, for automatic printing: the
 * order list loads it in a hidden frame and prints it. The API checks that
 * the order belongs to one of this person's branches, as for the order page.
 */
export default async function TicketPage({ params }: { params: Promise<{ order: string }> }) {
  await requireSession();
  const { order: orderId } = await params;
  const t = await getT();
  const locale = await getLocale();

  if (!/^[0-9a-f-]{36}$/i.test(orderId)) {
    return <p className="p-4 text-sm">{t("order.loadFailed")}</p>;
  }

  let order: OrderDetail;
  try {
    order = await api<OrderDetail>(`/owner/orders/${orderId}`);
  } catch (error) {
    return <p className="p-4 text-sm">{error instanceof ApiError ? error.message : t("order.loadFailed")}</p>;
  }

  return (
    <div className="mx-auto w-[80mm] bg-white p-2 print:w-auto print:p-0">
      <KitchenTicket order={order} t={t} locale={locale} qrSvg={await ticketQr(order.id)} />
    </div>
  );
}
