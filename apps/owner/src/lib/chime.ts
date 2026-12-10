/**
 * The new-order chime, and whether the kitchen wants it.
 *
 * Shared by the header's sound button and the live order banner, which sit in
 * different places in the page. Browser-only: every function here is called
 * from event handlers and effects, never during server rendering.
 */

const SOUND_KEY = "tastylife_owner_sound";
const SOUND_EVENT = "tastylife-sound-changed";
const BLOCKED_EVENT = "tastylife-sound-blocked";

let context: AudioContext | null = null;
let blocked = false;

/** The sound preference, kept per browser. Storage can be unavailable; sound then stays on. */
export function readSound(): boolean {
  try {
    return window.localStorage.getItem(SOUND_KEY) !== "off";
  } catch {
    return true;
  }
}

export function writeSound(on: boolean): void {
  try {
    window.localStorage.setItem(SOUND_KEY, on ? "on" : "off");
  } catch {}
  window.dispatchEvent(new Event(SOUND_EVENT));
}

export function subscribeSound(onChange: () => void): () => void {
  window.addEventListener("storage", onChange);
  window.addEventListener(SOUND_EVENT, onChange);
  return () => {
    window.removeEventListener("storage", onChange);
    window.removeEventListener(SOUND_EVENT, onChange);
  };
}

/** True when a chime was due but the browser had not yet allowed sound. */
export function readBlocked(): boolean {
  return blocked;
}

export function subscribeBlocked(onChange: () => void): () => void {
  window.addEventListener(BLOCKED_EVENT, onChange);
  return () => window.removeEventListener(BLOCKED_EVENT, onChange);
}

function setBlocked(value: boolean): void {
  if (blocked === value) return;
  blocked = value;
  window.dispatchEvent(new Event(BLOCKED_EVENT));
}

function audio(): AudioContext | null {
  if (context) return context;
  const Ctor =
    window.AudioContext ??
    (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
  if (!Ctor) return null;
  context = new Ctor();
  return context;
}

/**
 * Browsers allow sound only after the person has interacted with the page.
 * Called from any click or key press; once allowed, it stays allowed.
 */
export async function unlockSound(): Promise<void> {
  const ctx = audio();
  if (!ctx) return;
  try {
    await ctx.resume();
    setBlocked(ctx.state !== "running");
  } catch {}
}

/**
 * Whether this browser lets the page play sound yet. Called when the portal
 * opens: a browser that waits for a first tap says so at once, so the kitchen
 * taps at the start of the shift instead of missing the first order.
 */
export function checkSoundAllowed(): void {
  const ctx = audio();
  if (!ctx) return;
  setBlocked(ctx.state !== "running");
  ctx.onstatechange = () => setBlocked(ctx.state !== "running");
}

/**
 * Whether to ring again: an order still waits to be accepted and the last
 * ring was at least `everyMs` ago. Restaurant tablets keep ringing until
 * someone answers, so an order is never missed because one chime was.
 */
export function shouldRingAgain(waiting: number, lastRingAt: number, now: number, everyMs: number): boolean {
  return waiting > 0 && now - lastRingAt >= everyMs;
}

/** Two rising notes, twice: distinct from anything else in a kitchen. */
export function chime(): void {
  const ctx = audio();
  if (!ctx) return;

  if (ctx.state !== "running") {
    setBlocked(true);
    return;
  }

  const start = ctx.currentTime;
  [0, 0.18, 0.6, 0.78].forEach((offset, i) => {
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.type = "sine";
    osc.frequency.value = i % 2 === 0 ? 880 : 1175;
    gain.gain.setValueAtTime(0.0001, start + offset);
    gain.gain.exponentialRampToValueAtTime(0.35, start + offset + 0.02);
    gain.gain.exponentialRampToValueAtTime(0.0001, start + offset + 0.16);
    osc.connect(gain).connect(ctx.destination);
    osc.start(start + offset);
    osc.stop(start + offset + 0.18);
  });
}
