import { Card, Pill } from "./ui";
import { api } from "@/lib/api";
import { shortDateTime } from "@/lib/format";
import type { Locale } from "@/lib/format";
import type { Translator } from "@/lib/i18n/translate";
import type { AdminChatMessage } from "@/lib/operations-types";

/**
 * An order's chat between the customer and the driver, for support
 * (package "After ordering"; docs/ops/order-chat.md). Each reading is on the
 * audit trail with the reason given, so it is opened on purpose from the
 * order page, never loaded with it. Names are first names; numbers typed
 * into messages were hidden before they were stored; messages are deleted
 * after 30 days.
 */
export async function ChatLog({
  orderId,
  reason,
  t,
  locale,
}: {
  orderId: string;
  reason: string;
  t: Translator;
  locale: Locale;
}) {
  let messages: AdminChatMessage[] | null = null;
  let restaurant: AdminChatMessage[] = [];
  let days = 30;

  try {
    const data = await api<{
      messages?: AdminChatMessage[];
      restaurant_messages?: AdminChatMessage[];
      retention_days?: number;
    }>(
      `/admin/orders/${encodeURIComponent(orderId)}/chat?reason=${encodeURIComponent(reason)}`,
    );
    messages = Array.isArray(data.messages) ? data.messages : null;
    restaurant = Array.isArray(data.restaurant_messages)
      ? data.restaurant_messages
      : [];
    days = data.retention_days ?? 30;
  } catch {
    messages = null;
  }

  if (messages === null) {
    return (
      <Card title={t("chat.title")}>
        <p className="text-sm text-black/65">{t("chat.loadFailed")}</p>
      </Card>
    );
  }

  const threads: {
    key: string;
    title: string;
    left: AdminChatMessage["from"];
    list: AdminChatMessage[];
  }[] = [
    {
      key: "customer-driver",
      title: t("chat.title"),
      left: "driver",
      list: messages,
    },
    {
      key: "restaurant-driver",
      title: t("chat.titleRestaurantDriver"),
      left: "driver",
      list: restaurant.filter((m) => m.thread === "driver"),
    },
    {
      key: "restaurant-customer",
      title: t("chat.titleRestaurantCustomer"),
      left: "restaurant",
      list: restaurant.filter((m) => m.thread === "customer"),
    },
  ];

  return (
    <div className="space-y-4">
      <p className="m-0 text-sm text-black/65">{t("chat.explain", { days })}</p>
      {threads.map((thread) => (
        <Card key={thread.key} title={thread.title}>
          <Thread list={thread.list} left={thread.left} t={t} locale={locale} />
        </Card>
      ))}
    </div>
  );
}

function Thread({
  list,
  left,
  t,
  locale,
}: {
  list: AdminChatMessage[];
  left: AdminChatMessage["from"];
  t: Translator;
  locale: Locale;
}) {
  const role = (from: AdminChatMessage["from"]) =>
    t(
      from === "driver"
        ? "calls.role.driver"
        : from === "restaurant"
          ? "calls.role.restaurant"
          : "calls.role.customer",
    );

  return list.length === 0 ? (
    <p className="text-sm text-black/65">{t("chat.none")}</p>
  ) : (
    <ol className="space-y-2">
      {list.map((m) => (
        <li
          key={`${m.thread ?? "d"}-${m.id}`}
          data-message={m.id}
          className={m.from === left ? "text-left" : "text-right"}
        >
          <div className="inline-block max-w-[80%] rounded-lg bg-black/5 px-3 py-2 text-left text-sm">
            <p className="text-xs text-black/60">
              {m.sender_name || "—"} ({role(m.from)}) ·{" "}
              {shortDateTime(m.sent_at, locale)}
            </p>
            <p>{m.text}</p>
            <p className="mt-1 flex gap-2 text-xs text-black/60">
              {m.quick_reply && (
                <Pill tone="neutral">{t("chat.quickReply")}</Pill>
              )}
              {m.masked && <Pill tone="warn">{t("chat.masked")}</Pill>}
              {m.read_at
                ? t("chat.readAt", { time: shortDateTime(m.read_at, locale) })
                : t("chat.unread")}
            </p>
          </div>
        </li>
      ))}
    </ol>
  );
}
