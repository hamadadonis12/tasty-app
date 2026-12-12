"use client";

import { useActionState } from "react";

import { dispatchOrder } from "@/lib/actions";
import { useT } from "@/components/i18n-provider";

/**
 * Starting dispatch for one waiting order.
 *
 * The result is deliberately not just "done": dispatch can run correctly and
 * find nobody, and an operator told "dispatched" in that case walks away from
 * an order that is still sitting on the counter.
 */
export function DispatchButton({ orderId, reference }: { orderId: string; reference: string }) {
  const t = useT();
  const [state, submit, pending] = useActionState(dispatchOrder, null);

  return (
    <form action={submit} className="space-y-1">
      <input type="hidden" name="order" value={orderId} />
      <input type="hidden" name="reference" value={reference} />

      <button
        type="submit"
        disabled={pending}
        // Addressable by order, so a page with several waiting orders has
        // several distinct buttons rather than three identical ones - which is
        // what let an automated check dispatch the wrong order entirely.
        data-order={reference}
        aria-label={t("manual.dispatchReference", { reference })}
        className="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-on-primary disabled:opacity-60"
      >
        {pending ? t("src_c_dispatch_button.dispatching") : t("src_c_dispatch_button.dispatch")}
      </button>

      {state && (
        <p className={`text-xs ${state.ok ? "text-emerald-800" : "text-red-800"}`}>
          {state.message}
        </p>
      )}
    </form>
  );
}
