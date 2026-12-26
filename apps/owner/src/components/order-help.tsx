"use client";

import { Popover } from "@/components/menus";
import { useT } from "@/components/i18n-provider";

/** The order page's Help button: how to reach TastyLife support about this order. */
export function OrderHelp({
  reference,
  support,
}: {
  reference: string;
  support: { phone: string | null; whatsapp: string | null; email: string | null } | null;
}) {
  const t = useT();
  const row = "flex min-h-10 items-center rounded-control px-2 font-medium hover:bg-muted";

  return (
    <Popover
      label={t("order.help")}
      width="w-72"
      buttonClassName="inline-flex min-h-11 items-center justify-center rounded-control border border-line-strong bg-surface px-4 text-sm font-bold text-ink hover:bg-muted"
      button={<span>{t("order.help")}</span>}
    >
      {() => (
        <div className="space-y-1 p-1 text-sm">
          <p className="px-2 font-bold">{t("order.helpTitle")}</p>
          <p className="px-2 pb-1 text-ink-muted">{t("order.helpBody", { reference })}</p>
          {support?.phone && (
            <a href={`tel:${support.phone}`} className={row}>
              {t("order.helpCall", { phone: support.phone })}
            </a>
          )}
          {support?.whatsapp && (
            <a
              href={`https://wa.me/${support.whatsapp.replace(/[^0-9]/g, "")}?text=${encodeURIComponent(reference)}`}
              target="_blank"
              rel="noreferrer"
              className={row}
            >
              {t("order.helpWhatsapp")}
            </a>
          )}
          {support?.email && (
            <a href={`mailto:${support.email}?subject=${encodeURIComponent(reference)}`} className={row}>
              {support.email}
            </a>
          )}
        </div>
      )}
    </Popover>
  );
}
