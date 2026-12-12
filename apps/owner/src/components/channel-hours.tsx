"use client";

import { useState } from "react";

import { HoursEditor } from "@/components/hours-editor";
import type { Channel } from "@/lib/ops-types";
import type { OpeningHour } from "@/lib/types";
import { useT } from "@/components/i18n-provider";

/**
 * The week for all orders, and optionally its own week for delivery or for
 * pickup (restaurant ops, item 1). A channel with no hours of its own
 * follows the general week, which the tab says.
 */
export function ChannelHours({
  branchId,
  hours,
}: {
  branchId: string;
  hours: Record<Channel, OpeningHour[]>;
}) {
  const t = useT();
  const [channel, setChannel] = useState<Channel>("all");
  const tabs: Channel[] = ["all", "delivery", "pickup"];

  return (
    <div className="space-y-3">
      <div role="tablist" aria-label={t("channelHours.label")} className="flex flex-wrap gap-2">
        {tabs.map((c) => (
          <button
            key={c}
            type="button"
            role="tab"
            aria-selected={channel === c}
            onClick={() => setChannel(c)}
            className={`min-h-11 rounded-xl px-3 text-sm font-medium ${
              channel === c ? "bg-ink text-white" : "border border-black/15 bg-white"
            }`}
          >
            {t(`channelHours.${c}`)}
            {c !== "all" && hours[c].length === 0 && (
              <span className="ml-1 text-xs opacity-70">({t("channelHours.sameShort")})</span>
            )}
          </button>
        ))}
      </div>

      {channel !== "all" && (
        <p className="text-sm text-black/65">
          {hours[channel].length === 0 ? t("channelHours.followsGeneral") : t("channelHours.ownWeek")}
        </p>
      )}

      <HoursEditor key={`${branchId}-${channel}`} branchId={branchId} hours={hours[channel]} channel={channel} />
    </div>
  );
}
