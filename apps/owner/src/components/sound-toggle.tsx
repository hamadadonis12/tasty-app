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
      // On a phone only the speaker shows: the button still needs a name (S15).
      aria-label={soundOn ? t("live.soundOn") : t("live.soundOff")}
      title={soundOn ? t("live.soundOnHint") : t("live.soundOffHint")}
      className="inline-flex min-h-10 min-w-10 items-center justify-center gap-1.5 rounded-control px-2 text-sm font-medium text-ink-muted hover:bg-muted hover:text-ink aria-pressed:text-ink"
    >
      <BellIcon muted={!soundOn} />
      <span className="hidden 2xl:inline">{soundOn ? t("live.soundOn") : t("live.soundOff")}</span>
    </button>
  );
}

function BellIcon({ muted }: { muted: boolean }) {
  // A speaker: the bell in the top bar is now the notifications list.
  return (
    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d="M11 5 6 9H2v6h4l5 4V5z" />
      {muted ? <path d="M23 9l-6 6M17 9l6 6" /> : <path d="M15.54 8.46a5 5 0 0 1 0 7.07M19.07 4.93a10 10 0 0 1 0 14.14" />}
    </svg>
  );
}
