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

/**
 * The new-order bell: loud enough to hear over a busy counter.
 *
 * A counter bell rung three times: two bright strikes and a long ring, each
 * a mix of a bell's partials (fundamental, an octave and a fifth up, and a
 * high shimmer) through a compressor that keeps it at full volume without
 * cracking the speaker. About 2.2 seconds, and it repeats while an order
 * waits (live-order-alerts.tsx).
 */
export function chime(): void {
  const ctx = audio();
  if (!ctx) return;

  if (ctx.state !== "running") {
    setBlocked(true);
    return;
  }

  const out = ctx.createDynamicsCompressor();
  out.threshold.value = -10;
  out.knee.value = 6;
  out.ratio.value = 8;
  out.attack.value = 0.002;
  out.release.value = 0.25;
  const master = ctx.createGain();
  master.gain.value = 1;
  out.connect(master).connect(ctx.destination);

  const start = ctx.currentTime;
  for (const strike of BELL_STRIKES) strikeBell(ctx, out, start + strike.at, strike.length);
}

/** When each strike lands and how long it rings, in seconds. */
export const BELL_STRIKES: ReadonlyArray<{ at: number; length: number }> = [
  { at: 0, length: 0.45 },
  { at: 0.5, length: 0.45 },
  { at: 1.0, length: 1.2 },
];

/** A bell's partials: frequency ratio to the strike note, and loudness. */
const PARTIALS: ReadonlyArray<[number, number, OscillatorType]> = [
  [1, 0.9, "triangle"],
  [2, 0.55, "sine"],
  [3, 0.35, "sine"],
  [4.2, 0.2, "sine"],
  [5.4, 0.12, "square"],
];

function strikeBell(ctx: AudioContext, out: AudioNode, at: number, length: number): void {
  const note = 1046.5; // C6: cuts through kitchen noise without being shrill.
  for (const [ratio, level, type] of PARTIALS) {
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.type = type;
    osc.frequency.value = note * ratio;
    // Higher partials die away faster, as on a real bell.
    const decay = length / (1 + (ratio - 1) * 0.6);
    gain.gain.setValueAtTime(0.0001, at);
    gain.gain.exponentialRampToValueAtTime(level, at + 0.004);
    gain.gain.exponentialRampToValueAtTime(0.0001, at + decay);
    osc.connect(gain).connect(out);
    osc.start(at);
    osc.stop(at + decay + 0.05);
  }
}
