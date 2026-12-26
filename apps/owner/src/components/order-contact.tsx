"use client";

import { createContext, useCallback, useContext, useEffect, useRef, useState } from "react";

import { useCalls, PhoneIcon } from "@/components/call-provider";
import { useT } from "@/components/i18n-provider";
import { markChatRead, readChat, sendChat, type ChatThread, type ChatView } from "@/lib/contact-actions";

type ContactApi = {
  open: (thread: ChatThread) => void;
  unread: { driver: number; customer: number };
};

const ContactContext = createContext<ContactApi>({ open: () => undefined, unread: { driver: 0, customer: 0 } });

/**
 * The order page's messages with the driver and the customer (agreed
 * design, "Chat"): a panel from the right with a tab per person, quick
 * replies, and the call button. The restaurant may write to either; the
 * customer can only answer what the restaurant wrote.
 */
export function OrderContact({
  orderId,
  reference,
  hasDriver,
  driverName,
  customerName,
  children,
}: {
  orderId: string;
  reference: string;
  hasDriver: boolean;
  driverName: string | null;
  customerName: string | null;
  children: React.ReactNode;
}) {
  const t = useT();
  const calls = useCalls();
  const [thread, setThread] = useState<ChatThread | null>(null);
  const [view, setView] = useState<ChatView | null>(null);
  const [unread, setUnread] = useState({ driver: 0, customer: 0 });
  const [text, setText] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [sending, setSending] = useState(false);
  const list = useRef<HTMLOListElement | null>(null);
  const input = useRef<HTMLTextAreaElement | null>(null);

  const load = useCallback(
    async (which: ChatThread) => {
      const result = await readChat(orderId, which);
      if (!result.ok) {
        setError(result.message);
        return;
      }
      if (!Array.isArray(result.data?.messages)) return;
      setError(null);
      setView(result.data);
      if (result.data.unread_by_thread) setUnread(result.data.unread_by_thread);
      const last = [...result.data.messages].reverse().find((m) => !m.mine);
      if (last && !last.read_at) {
        await markChatRead(orderId, which, last.id);
        setUnread((u) => ({ ...u, [which]: 0 }));
      }
    },
    [orderId],
  );

  // Open: read now and every few seconds. Closed: only the badges, slowly.
  useEffect(() => {
    if (thread) {
      const first = setTimeout(() => void load(thread), 0);
      const timer = setInterval(() => void load(thread), 3000);
      return () => {
        clearTimeout(first);
        clearInterval(timer);
      };
    }
    const badges = async () => {
      const result = await readChat(orderId, "customer");
      if (result.ok && result.data?.unread_by_thread) setUnread(result.data.unread_by_thread);
    };
    const first = setTimeout(() => void badges(), 0);
    const timer = setInterval(badges, 15000);
    return () => {
      clearTimeout(first);
      clearInterval(timer);
    };
  }, [thread, load, orderId]);

  useEffect(() => {
    list.current?.scrollTo({ top: list.current.scrollHeight });
  }, [view?.messages.length]);

  useEffect(() => {
    if (!thread) return;
    const close = (event: KeyboardEvent) => event.key === "Escape" && setThread(null);
    window.addEventListener("keydown", close);
    return () => window.removeEventListener("keydown", close);
  }, [thread]);

  const send = async (quick: string | null) => {
    if (!thread || sending || (!quick && text.trim() === "")) return;
    setSending(true);
    const result = await sendChat(orderId, thread, quick ? null : text.trim(), quick, crypto.randomUUID());
    setSending(false);
    if (!result.ok) {
      setError(result.message);
      return;
    }
    if (!quick) setText("");
    await load(thread);
    input.current?.focus();
  };

  const name = thread === "driver" ? (view?.other.first_name || driverName || t("contact.driver")) : (view?.other.first_name || customerName || t("contact.customer"));
  const initials = name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join("");

  return (
    <ContactContext.Provider value={{ open: setThread, unread }}>
      {children}

      {thread && (
        <>
          <div aria-hidden="true" className="fixed inset-0 z-40 bg-[#1b1714]/10" onClick={() => setThread(null)} />
          <aside
            role="dialog"
            aria-modal="true"
            aria-label={t("contact.panel", { reference })}
            className="fixed inset-y-0 right-0 z-50 flex w-full max-w-[27.5rem] flex-col bg-surface shadow-[-20px_0_50px_rgba(31,26,20,.16)]"
          >
            <header className="flex items-center gap-3 border-b border-line px-5 py-4">
              <span aria-hidden="true" className="inline-flex h-11 w-11 items-center justify-center rounded-full bg-brand-soft text-sm font-extrabold text-brand-text">
                {initials || "?"}
              </span>
              <div className="min-w-0 flex-1">
                <p className="truncate text-lg font-extrabold text-ink">{name}</p>
                <p className="text-xs font-semibold text-ink-muted">{t("contact.orderLine", { reference })}</p>
              </div>
              <button
                type="button"
                disabled={calls.busy || (thread === "driver" && !hasDriver)}
                onClick={() => void calls.start(orderId, thread)}
                aria-label={t("contact.call", { name })}
                className="inline-flex h-11 w-11 items-center justify-center rounded-full bg-success-soft text-success hover:brightness-95 disabled:opacity-40"
              >
                <PhoneIcon className="h-5 w-5" />
              </button>
              <button
                type="button"
                onClick={() => setThread(null)}
                aria-label={t("contact.close")}
                className="inline-flex h-11 w-11 items-center justify-center rounded-full border border-line-strong text-ink hover:bg-muted"
              >
                <svg viewBox="0 0 24 24" className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round"><path d="M6 6l12 12M18 6 6 18" /></svg>
              </button>
            </header>

            <div role="tablist" aria-label={t("contact.who")} className="flex gap-2 border-b border-line px-5 py-3">
              {(["customer", "driver"] as const).map((which) => (
                <button
                  key={which}
                  role="tab"
                  type="button"
                  aria-selected={thread === which}
                  disabled={which === "driver" && !hasDriver}
                  onClick={() => {
                    setView(null);
                    setThread(which);
                  }}
                  className={`inline-flex min-h-9 items-center gap-1.5 rounded-full px-4 text-sm font-bold disabled:opacity-40 ${thread === which ? "bg-[#2B2826] text-snow" : "text-ink hover:bg-muted"}`}
                >
                  {which === "customer" ? t("contact.customer") : driverName ? t("contact.driverNamed", { name: driverName }) : t("contact.driver")}
                  {unread[which] > 0 && thread !== which && <span className="tl-num rounded-full bg-brand px-1.5 text-xs text-[#141414]">{unread[which]}</span>}
                </button>
              ))}
            </div>

            <ol ref={list} aria-live="polite" className="flex-1 space-y-2.5 overflow-y-auto bg-muted/40 px-5 py-4">
              {view && view.messages.length === 0 && (
                <li className="mx-auto max-w-[18rem] pt-10 text-center text-sm text-ink-muted">
                  {thread === "customer" ? t("contact.emptyCustomer") : t("contact.emptyDriver")}
                </li>
              )}
              {view?.messages.map((m) => (
                <li key={m.id} className={`flex ${m.mine ? "justify-end" : "justify-start"}`}>
                  <div className={`max-w-[80%] rounded-2xl px-3.5 py-2.5 text-[0.9375rem] ${m.mine ? "bg-[#2B2826] text-snow" : "border border-line bg-surface text-ink"}`}>
                    <p className="whitespace-pre-wrap break-words">{m.text}</p>
                    <p className={`mt-1 text-[0.6875rem] ${m.mine ? "text-snow/60" : "text-ink-muted"}`}>
                      {new Date(m.sent_at).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" })}
                      {m.mine && m.read_at ? ` · ${t("contact.read")}` : ""}
                      {m.masked ? ` · ${t("contact.numberHidden")}` : ""}
                    </p>
                  </div>
                </li>
              ))}
            </ol>

            <footer className="space-y-3 border-t border-line px-5 py-4">
              {view && !view.open ? (
                <p className="text-sm text-ink-muted">{t("contact.closed")}</p>
              ) : (
                <>
                  {view && view.quick_replies.length > 0 && (
                    <div className="flex flex-wrap gap-2">
                      {view.quick_replies.map((q) => (
                        <button
                          key={q.code}
                          type="button"
                          disabled={sending}
                          onClick={() => void send(q.code)}
                          className="min-h-9 rounded-full border border-line-strong bg-surface px-3 text-sm text-ink hover:bg-muted disabled:opacity-50"
                        >
                          {q.text}
                        </button>
                      ))}
                    </div>
                  )}
                  <form
                    className="flex items-end gap-2"
                    onSubmit={(event) => {
                      event.preventDefault();
                      void send(null);
                    }}
                  >
                    <label htmlFor="contact-text" className="sr-only">
                      {t("contact.writeTo", { name })}
                    </label>
                    <textarea
                      id="contact-text"
                      ref={input}
                      rows={1}
                      maxLength={500}
                      value={text}
                      placeholder={t("contact.writeTo", { name })}
                      onChange={(event) => setText(event.target.value)}
                      onKeyDown={(event) => {
                        if (event.key === "Enter" && !event.shiftKey) {
                          event.preventDefault();
                          void send(null);
                        }
                      }}
                      className="max-h-32 min-h-12 flex-1 resize-none rounded-xl border border-line-strong bg-surface px-3.5 py-3 text-[0.9375rem]"
                    />
                    <button type="submit" disabled={sending || text.trim() === ""} className="min-h-12 rounded-xl bg-brand px-5 text-sm font-extrabold text-[#141414] disabled:opacity-50">
                      {t("contact.send")}
                    </button>
                  </form>
                  <p className="text-xs text-ink-subtle">{view?.privacy_note}</p>
                </>
              )}
              {error && <p role="alert" className="text-sm text-danger">{error}</p>}
            </footer>
          </aside>
        </>
      )}
    </ContactContext.Provider>
  );
}

/** A "Message" button on the order page; opens the panel on that person. */
export function MessageButton({ thread, className, children }: { thread: ChatThread; className: string; children: React.ReactNode }) {
  const { open, unread } = useContext(ContactContext);

  return (
    <button type="button" onClick={() => open(thread)} className={className}>
      {children}
      {(unread?.[thread] ?? 0) > 0 && <span className="tl-num ml-1.5 rounded-full bg-brand px-1.5 text-xs font-bold text-[#141414]">{unread[thread]}</span>}
    </button>
  );
}

/** A "Call" button on the order page. */
export function CallButton({ orderId, who, className, children, disabled = false }: { orderId: string; who: ChatThread; className: string; children: React.ReactNode; disabled?: boolean }) {
  const calls = useCalls();

  return (
    <button type="button" disabled={disabled || calls.busy} onClick={() => void calls.start(orderId, who)} className={className}>
      {children}
    </button>
  );
}
