"use client";

import { createContext, useCallback, useContext, useEffect, useRef, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { callAction, currentCall, readSignals, sendSignals, startCall, type CallView, type ChatThread } from "@/lib/contact-actions";

type CallsApi = {
  /** Call the order's driver or customer from this browser. */
  start: (order: string, who: ChatThread) => Promise<void>;
  busy: boolean;
};

const CallsContext = createContext<CallsApi>({ start: async () => undefined, busy: false });

export function useCalls(): CallsApi {
  return useContext(CallsContext);
}

const LIVE = new Set(["ringing", "active"]);

/**
 * In-app calls from the restaurant portal (owner request, Dec 2026), over
 * the internet like the driver and customer apps: nobody sees a phone
 * number. The browser speaks WebRTC; the API carries the offer, answer and
 * network candidates (the same JSON the apps send), so a portal and a phone
 * connect to each other.
 *
 * Mounted once in the portal: a driver calling the branch rings on any page,
 * and a call goes on while the person moves between pages.
 */
export function CallProvider({ children }: { children: React.ReactNode }) {
  const t = useT();
  const [call, setCall] = useState<CallView | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [muted, setMuted] = useState(false);
  const [speaker, setSpeaker] = useState(true);
  const [now, setNow] = useState(() => Date.now());
  const pc = useRef<RTCPeerConnection | null>(null);
  const local = useRef<MediaStream | null>(null);
  const audio = useRef<HTMLAudioElement | null>(null);
  const lastSignal = useRef(0);
  const pending = useRef<string[]>([]);
  const flush = useRef<ReturnType<typeof setTimeout> | null>(null);
  const role = useRef<"caller" | "callee">("caller");
  const answered = useRef(false);

  const cleanup = useCallback(() => {
    pc.current?.close();
    pc.current = null;
    local.current?.getTracks().forEach((track) => track.stop());
    local.current = null;
    lastSignal.current = 0;
    pending.current = [];
    answered.current = false;
    setMuted(false);
  }, []);

  /** The connection, with the microphone; candidates go out in small batches. */
  const connect = useCallback(async (view: CallView) => {
    const servers = view.connection?.ice_servers ?? [{ urls: "stun:stun.l.google.com:19302" }];
    const stream = await navigator.mediaDevices.getUserMedia({ audio: true, video: false });
    local.current = stream;
    const peer = new RTCPeerConnection({ iceServers: servers as RTCIceServer[] });
    stream.getTracks().forEach((track) => peer.addTrack(track, stream));
    peer.ontrack = (event) => {
      if (audio.current) audio.current.srcObject = event.streams[0] ?? null;
    };
    peer.onicecandidate = (event) => {
      if (!event.candidate?.candidate) return;
      pending.current.push(JSON.stringify({ candidate: event.candidate.candidate, sdpMid: event.candidate.sdpMid, sdpMLineIndex: event.candidate.sdpMLineIndex }));
      if (flush.current) return;
      flush.current = setTimeout(() => {
        flush.current = null;
        const batch = pending.current.splice(0, 30);
        void sendSignals(view.id, batch.map((payload) => ({ kind: "candidate" as const, payload })));
      }, 300);
    };
    pc.current = peer;
    return peer;
  }, []);

  const fail = useCallback(
    async (view: CallView | null, message: string) => {
      setError(message);
      if (view) await callAction(view.id, "end", "failed");
      cleanup();
      setCall(null);
    },
    [cleanup],
  );

  const start = useCallback(
    async (order: string, who: ChatThread) => {
      if (call) return;
      setError(null);
      const result = await startCall(order, who);
      if (!result.ok) {
        setError(result.message);
        return;
      }
      role.current = "caller";
      setCall(result.data);
      try {
        const peer = await connect(result.data);
        const offer = await peer.createOffer({ offerToReceiveAudio: true });
        await peer.setLocalDescription(offer);
        await sendSignals(result.data.id, [{ kind: "offer", payload: JSON.stringify({ sdp: offer.sdp, type: offer.type }) }]);
      } catch {
        await fail(result.data, t("call.noMicrophone"));
      }
    },
    [call, connect, fail, t],
  );

  const accept = useCallback(async () => {
    if (!call) return;
    const result = await callAction(call.id, "accept");
    if (!result.ok) {
      setError(result.message);
      setCall(null);
      return;
    }
    role.current = "callee";
    setCall(result.data);
    try {
      await connect(result.data);
    } catch {
      await fail(result.data, t("call.noMicrophone"));
    }
  }, [call, connect, fail, t]);

  const hangUp = useCallback(async () => {
    if (!call) return;
    const incomingRinging = call.direction === "incoming" && call.status === "ringing";
    await callAction(call.id, incomingRinging ? "decline" : "end");
    cleanup();
    setCall(null);
  }, [call, cleanup]);

  // Idle: look for a call ringing at the branch (a driver calling).
  useEffect(() => {
    if (call) return;
    let stopped = false;
    const look = async () => {
      const found = await currentCall();
      if (!stopped && found && LIVE.has(found.status) && found.direction === "incoming") setCall(found);
    };
    void look();
    const timer = setInterval(look, 4000);
    return () => {
      stopped = true;
      clearInterval(timer);
    };
  }, [call]);

  // In a call: read the other side's messages, and the call's state.
  useEffect(() => {
    if (!call || !LIVE.has(call.status)) return;
    if (call.direction === "incoming" && call.status === "ringing") {
      // Ringing here: only watch whether the caller gave up.
      const timer = setInterval(async () => {
        const found = await currentCall();
        if (!found || found.id !== call.id) setCall(null);
      }, 2000);
      return () => clearInterval(timer);
    }

    let stopped = false;
    const timer = setInterval(async () => {
      const result = await readSignals(call.id, lastSignal.current);
      if (stopped || !result.ok) return;
      lastSignal.current = result.data.last_id;
      const peer = pc.current;
      for (const signal of result.data.signals) {
        if (!peer) break;
        try {
          if (signal.kind === "offer" && role.current === "callee" && !answered.current) {
            answered.current = true;
            await peer.setRemoteDescription(JSON.parse(signal.payload) as RTCSessionDescriptionInit);
            const answer = await peer.createAnswer();
            await peer.setLocalDescription(answer);
            await sendSignals(call.id, [{ kind: "answer", payload: JSON.stringify({ sdp: answer.sdp, type: answer.type }) }]);
          } else if (signal.kind === "answer" && role.current === "caller") {
            await peer.setRemoteDescription(JSON.parse(signal.payload) as RTCSessionDescriptionInit);
          } else if (signal.kind === "candidate") {
            await peer.addIceCandidate(JSON.parse(signal.payload) as RTCIceCandidateInit);
          }
        } catch {
          // One bad message is not fatal: the others usually connect.
        }
      }
      if (result.data.call.status !== call.status || result.data.call.answered_at !== call.answered_at) setCall(result.data.call);
      if (!LIVE.has(result.data.call.status)) {
        cleanup();
        setError(result.data.call.status === "declined" ? t("call.declined") : result.data.call.status === "missed" ? t("call.noAnswer") : null);
        setTimeout(() => setCall(null), 1200);
      }
    }, 1000);
    return () => {
      stopped = true;
      clearInterval(timer);
    };
  }, [call, cleanup, t]);

  // The clock on an answered call.
  useEffect(() => {
    if (call?.status !== "active") return;
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, [call?.status]);

  useEffect(() => {
    local.current?.getAudioTracks().forEach((track) => (track.enabled = !muted));
  }, [muted]);

  useEffect(() => {
    if (audio.current) audio.current.muted = !speaker;
  }, [speaker]);

  useEffect(() => cleanup, [cleanup]);

  // A driver calling the branch: a ring the kitchen hears (two short tones,
  // every two seconds), until someone answers or it stops.
  const ringingIn = call?.direction === "incoming" && call.status === "ringing";
  useEffect(() => {
    if (!ringingIn || typeof AudioContext === "undefined") return;
    const sound = new AudioContext();
    const tone = (at: number) => {
      const osc = sound.createOscillator();
      const gain = sound.createGain();
      osc.frequency.value = 880;
      gain.gain.setValueAtTime(0.0001, at);
      gain.gain.exponentialRampToValueAtTime(0.25, at + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, at + 0.35);
      osc.connect(gain).connect(sound.destination);
      osc.start(at);
      osc.stop(at + 0.4);
    };
    const ring = () => {
      tone(sound.currentTime);
      tone(sound.currentTime + 0.5);
    };
    ring();
    const timer = setInterval(ring, 2000);
    return () => {
      clearInterval(timer);
      void sound.close();
    };
  }, [ringingIn]);

  const seconds = call?.answered_at ? Math.max(0, Math.floor((now - new Date(call.answered_at).getTime()) / 1000)) : 0;
  const clock = `${String(Math.floor(seconds / 60)).padStart(2, "0")}:${String(seconds % 60).padStart(2, "0")}`;
  const ringingHere = call?.direction === "incoming" && call.status === "ringing";
  const who = call ? (call.other.role === "driver" ? t("call.roleDriver") : call.other.role === "customer" ? t("call.roleCustomer") : "") : "";

  return (
    <CallsContext.Provider value={{ start, busy: call !== null }}>
      {children}
      <audio ref={audio} autoPlay playsInline className="hidden" />

      {call && (
        <div role="dialog" aria-modal="true" aria-label={t("call.dialog")} className="fixed inset-0 z-[70] flex items-center justify-center bg-[#1b1714]/35 p-4 backdrop-blur-sm">
          <div className="w-full max-w-[28.5rem] rounded-[1.75rem] bg-[#2B2826] px-8 py-8 text-center text-snow shadow-[0_30px_80px_rgba(0,0,0,.35)]">
            <p className="text-sm text-snow/60">{t("call.overline", { reference: call.order_reference })}</p>
            <span
              aria-hidden="true"
              className={`mx-auto mt-5 flex h-24 w-24 items-center justify-center rounded-full border-[3px] text-2xl font-extrabold ${call.status === "active" ? "border-[#1E9E5A]" : "border-brand"} ${ringingHere || call.status === "ringing" ? "animate-pulse" : ""}`}
            >
              {(call.other.first_name || "?").slice(0, 1).toUpperCase()}
            </span>
            <p className="mt-4 text-2xl font-extrabold">{call.other.first_name || t("call.unknown")}</p>
            <p className="text-sm text-snow/60">{who}</p>
            <p className="tl-num mt-4 text-[2rem] font-extrabold" aria-live="polite">
              {call.status === "active" ? clock : ringingHere ? t("call.incoming") : call.status === "ringing" ? t("call.ringing") : t("call.ended")}
            </p>

            <div className="mt-6 flex items-center justify-center gap-4">
              {ringingHere ? (
                <>
                  <button type="button" onClick={() => void hangUp()} aria-label={t("call.decline")} className="flex h-16 w-16 items-center justify-center rounded-full bg-danger text-snow">
                    <svg viewBox="0 0 24 24" className="h-6 w-6" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round"><path d="M6 6l12 12M18 6 6 18" /></svg>
                  </button>
                  <button type="button" onClick={() => void accept()} aria-label={t("call.accept")} className="flex h-16 w-16 items-center justify-center rounded-full bg-[#1E9E5A] text-snow">
                    <PhoneIcon />
                  </button>
                </>
              ) : (
                <>
                  <button
                    type="button"
                    aria-pressed={muted}
                    onClick={() => setMuted((m) => !m)}
                    aria-label={muted ? t("call.unmute") : t("call.mute")}
                    className={`flex h-14 w-14 items-center justify-center rounded-full ${muted ? "bg-snow text-[#2B2826]" : "bg-snow/10 text-snow"}`}
                  >
                    <svg viewBox="0 0 24 24" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                      <rect x="9" y="3" width="6" height="11" rx="3" />
                      <path d="M5 11a7 7 0 0 0 14 0M12 18v3" />
                      {muted && <path d="M4 4l16 16" />}
                    </svg>
                  </button>
                  <button
                    type="button"
                    aria-pressed={!speaker}
                    onClick={() => setSpeaker((s) => !s)}
                    aria-label={speaker ? t("call.speakerOff") : t("call.speakerOn")}
                    className={`flex h-14 w-14 items-center justify-center rounded-full ${speaker ? "bg-snow/10 text-snow" : "bg-snow text-[#2B2826]"}`}
                  >
                    <svg viewBox="0 0 24 24" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                      <path d="M4 9v6h4l5 4V5L8 9H4z" />
                      {speaker ? <path d="M16 9a4 4 0 0 1 0 6M18.5 6.5a8 8 0 0 1 0 11" /> : <path d="M17 9l4 6M21 9l-4 6" />}
                    </svg>
                  </button>
                  <button type="button" onClick={() => void hangUp()} aria-label={t("call.hangUp")} className="flex h-16 w-16 items-center justify-center rounded-full bg-danger text-snow">
                    <svg viewBox="0 0 24 24" className="h-6 w-6" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round"><path d="M6 6l12 12M18 6 6 18" /></svg>
                  </button>
                </>
              )}
            </div>
            <p className="mx-auto mt-6 max-w-xs text-xs leading-relaxed text-snow/55">{t("call.privacy")}</p>
          </div>
        </div>
      )}

      {error && !call && (
        <div role="alert" className="fixed bottom-5 left-1/2 z-[70] -translate-x-1/2 rounded-full bg-[#2B2826] px-5 py-3 text-sm font-semibold text-snow shadow-lg">
          {error}
          <button type="button" onClick={() => setError(null)} aria-label={t("call.dismiss")} className="ml-3 text-snow/60">
            ×
          </button>
        </div>
      )}
    </CallsContext.Provider>
  );
}

export function PhoneIcon({ className = "h-6 w-6" }: { className?: string }) {
  return (
    <svg viewBox="0 0 24 24" className={className} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2" />
    </svg>
  );
}
