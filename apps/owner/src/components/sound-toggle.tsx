"use client";

import { useSyncExternalStore } from "react";

import { chime, readSound, subscribeSound, unlockSound, writeSound } from "@/lib/chime";
import { useT } from "./i18n-provider";

/** The header's on/off switch for the new-order chime. Turning it on plays it once. */
export function SoundToggle() {
  const t = useT();
  const soundOn = useSyncExternalStore(subscribeSound, readSound, () => true);

  const toggle = () => {
    const next = !soundOn;
    writeSound(next);
    if (next) void unlockSound().then(chime);
  };

  return (
    <button
      type="button"
      onClick={toggle}
      aria-pressed={soundOn}
      title={soundOn ? t("live.soundOnHint") : t("live.soundOffHint")}
      className="inline-flex items-center gap-1.5 rounded-xl border border-black/15 bg-white px-3 py-2 text-sm font-medium hover:bg-black/5"
    >
      <BellIcon muted={!soundOn} />
      <span className="hidden md:inline">{soundOn ? t("live.soundOn") : t("live.soundOff")}</span>
    </button>
  );
}

function BellIcon({ muted }: { muted: boolean }) {
  return (
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9" />
      <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0" />
      {muted && <path d="M3 3l18 18" />}
    </svg>
  );
}
