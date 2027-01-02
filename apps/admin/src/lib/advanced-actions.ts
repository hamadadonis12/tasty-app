"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { MessageKey } from "./i18n/messages";
import type { AudienceCount, SegmentRules } from "./advanced-types";
import type { OperationResult } from "./operations-actions";
import { isGoodwillReason } from "./support-types";
import { moreLanguages } from "@/lib/more-languages";

/**
 * Changes for marketing, the live operations map, live support chat,
 * vouchers (close-out). Same contract as operations-actions.ts: server
 * actions, so the session token stays on the server; each returns a plain
 * message; a write a double click could repeat carries a duplicate-protection
 * key.
 */

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const optional = (form: FormData, name: string): string | null => text(form, name) || null;
const whole = (form: FormData, name: string): number | null => {
  const raw = text(form, name);
  if (raw === "") return null;
  const n = Number(raw);
  return Number.isFinite(n) ? Math.round(n) : null;
};
/** "12.50" typed by a person, as minor units. */
const minor = (form: FormData, name: string): number | null => {
  const raw = text(form, name).replace(/\s/g, "").replace(",", ".");
  if (raw === "" || !/^\d+(\.\d{1,2})?$/.test(raw)) return null;
  return Math.round(Number(raw) * 100);
};
const checked = (form: FormData, name: string): boolean => form.get(name) === "on" || form.get(name) === "1";
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);
/** "10:30" as minutes after midnight. */
const clock = (form: FormData, name: string): number | null => {
  const match = /^(\d{1,2}):(\d{2})$/.exec(text(form, name));
  if (!match) return null;
  const minutes = Number(match[1]) * 60 + Number(match[2]);
  return minutes < 1440 ? minutes : null;
};
/** A date and time typed in the console, read as Kinshasa time (UTC+1). */
const kinshasa = (value: string | null): string | null => (value ? `${value.length === 16 ? `${value}:00` : value}+01:00` : null);

function keyFor(path: string, body: unknown): string {
  const window = Math.floor(Date.now() / 120_000);
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${window}`).digest("hex").slice(0, 64);
}

async function send(path: string, method: string, body: unknown, success: MessageKey, revalidate: string[], idempotent = false): Promise<OperationResult> {
  const t = await getT();

  try {
    await api(path, { method, body, ...(idempotent ? { idempotencyKey: keyFor(path, body) } : {}) });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }

    return { ok: false, message: t("ops.failed") };
  }

  for (const p of revalidate) revalidatePath(p);

  return { ok: true, message: t(success) };
}

async function refuse(key: MessageKey): Promise<OperationResult> {
  return { ok: false, message: (await getT())(key) };
}

// --- Marketing ---------------------------------------------------------------

/** The segment rules from a form: only what was filled in. */
export async function rulesFromForm(form: FormData): Promise<SegmentRules> {
  const many = (name: string): string[] => form.getAll(name).map(String).filter((v) => v !== "");
  const rules: SegmentRules = {};

  const cities = many("city_ids").filter(uuid);
  if (cities.length) rules.city_ids = cities;
  const zones = many("zone_ids").filter(uuid);
  if (zones.length) rules.zone_ids = zones;
  const cuisines = many("cuisine_ids").filter(uuid);
  if (cuisines.length) rules.cuisine_ids = cuisines;
  const languages = many("languages");
  if (languages.length) rules.languages = languages;
  const platforms = many("platforms");
  if (platforms.length) rules.platforms = platforms;
  const tiers = many("tiers");
  if (tiers.length) rules.tiers = tiers;

  const after = optional(form, "last_order_after");
  if (after) rules.last_order_after = after;
  const before = optional(form, "last_order_before");
  if (before) rules.last_order_before = before;

  for (const name of ["min_orders", "max_orders", "lapsed_days"] as const) {
    const n = whole(form, name);
    if (n !== null) rules[name] = n;
  }
  const spendMin = minor(form, "spend_min");
  const spendMax = minor(form, "spend_max");
  if (spendMin !== null) rules.spend_min = spendMin;
  if (spendMax !== null) rules.spend_max = spendMax;
  if (spendMin !== null || spendMax !== null) rules.spend_currency = text(form, "spend_currency") === "USD" ? "USD" : "CDF";
  if (checked(form, "never_ordered")) rules.never_ordered = true;

  return rules;
}

/** The live count while rules are being chosen; null when it could not be counted. */
export async function previewAudience(rules: SegmentRules): Promise<AudienceCount | null> {
  try {
    return await api<AudienceCount>("/admin/marketing/audience-preview", { method: "POST", body: { rules } });
  } catch {
    return null;
  }
}

export async function saveSegment(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const name = text(form, "name");
  if (name.length < 2) return refuse("mkt.nameNeeded");
  const id = text(form, "segment");
  const body = { name, rules: await rulesFromForm(form) };

  return uuid(id)
    ? send(`/admin/marketing/segments/${id}`, "PATCH", body, "mkt.segmentSaved", ["/marketing"])
    : send("/admin/marketing/segments", "POST", body, "mkt.segmentSaved", ["/marketing"]);
}

export async function archiveSegment(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "segment");
  if (!uuid(id)) return refuse("ops.failed");
  return send(`/admin/marketing/segments/${id}/archive`, "POST", {}, "mkt.segmentArchived", ["/marketing"]);
}

export async function createCampaign(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const type = text(form, "type");
  const variants = (["A", "B"] as const)
    .map((code) => ({
      code,
      split_percent: whole(form, `split_${code}`) ?? 0,
      title_en: text(form, `title_en_${code}`),
      body_en: text(form, `body_en_${code}`),
      title_fr: text(form, `title_fr_${code}`),
      body_fr: text(form, `body_fr_${code}`),
      ...moreLanguages(form, ["title", "body"], `_${code}`),
    }))
    .filter((v) => v.code === "A" || v.title_en !== "" || v.title_fr !== "");

  if (variants.length === 1) variants[0].split_percent = 100;
  if (variants.reduce((sum, v) => sum + v.split_percent, 0) !== 100) return refuse("mkt.splitMustBe100");

  const quiet = checked(form, "respect_quiet_hours");
  const body = {
    name: text(form, "name"),
    type,
    trigger: type === "automated" ? optional(form, "trigger") : null,
    trigger_delay: type === "automated" ? whole(form, "trigger_delay") : null,
    segment_id: uuid(text(form, "segment_id")) ? text(form, "segment_id") : null,
    channel_push: checked(form, "channel_push"),
    channel_inbox: checked(form, "channel_inbox"),
    channel_sms: checked(form, "channel_sms"),
    image_url: optional(form, "image_url"),
    deep_link_type: optional(form, "deep_link_type"),
    deep_link_target: optional(form, "deep_link_target"),
    send_at: kinshasa(optional(form, "send_at")),
    recurrence: type === "recurring" ? optional(form, "recurrence") : null,
    recurrence_ends_at: type === "recurring" ? kinshasa(optional(form, "recurrence_ends_at")) : null,
    respect_quiet_hours: quiet,
    quiet_start: quiet ? clock(form, "quiet_start") : null,
    quiet_end: quiet ? clock(form, "quiet_end") : null,
    frequency_cap: whole(form, "frequency_cap"),
    variants,
  };

  return send("/admin/marketing/campaigns", "POST", body, "mkt.campaignSaved", ["/marketing"], true);
}

export async function campaignAction(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "campaign");
  const action = text(form, "action");
  if (!uuid(id) || !["launch", "pause", "resume", "cancel"].includes(action)) return refuse("ops.failed");

  return send(`/admin/marketing/campaigns/${id}/${action}`, "POST", {}, "mkt.campaignUpdated", ["/marketing", `/marketing/${id}`], true);
}

export async function testCampaign(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "campaign");
  if (!uuid(id)) return refuse("ops.failed");
  return send(`/admin/marketing/campaigns/${id}/test`, "POST", {}, "mkt.testSent", [`/marketing/${id}`]);
}

export async function addTestRecipient(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  return send("/admin/marketing/test-recipients", "POST", { phone: text(form, "phone").replace(/\s/g, "") }, "mkt.testRecipientAdded", ["/marketing"]);
}

export async function removeTestRecipient(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = whole(form, "recipient");
  if (id === null) return refuse("ops.failed");
  return send(`/admin/marketing/test-recipients/${id}`, "DELETE", undefined, "mkt.testRecipientRemoved", ["/marketing"]);
}

// --- Live operations map ------------------------------------------------------

export async function offerToDriver(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const delivery = text(form, "delivery");
  const driver = text(form, "driver_id");
  const reason = text(form, "reason");
  if (!uuid(delivery) || !uuid(driver)) return refuse("lmap.chooseDriver");
  if (reason.length < 3) return refuse("lmap.reasonNeeded");

  return send(`/admin/deliveries/${delivery}/offer-to-driver`, "POST", { driver_id: driver, reason }, "lmap.offered", ["/live-map"], true);
}

// --- Support chat ---------------------------------------------------------------

export async function takeChat(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "chat");
  if (!uuid(id)) return refuse("ops.failed");
  return send(`/admin/support/chats/${id}/assign`, "POST", {}, "chat.taken", ["/support/chats", `/support/chats/${id}`]);
}

export async function replyToChat(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "chat");
  const body = text(form, "body");
  if (!uuid(id)) return refuse("ops.failed");
  if (body === "") return refuse("chat.writeSomething");
  const canned = text(form, "canned_reply_id");

  // Says whether the customer's phone is told, as the API reports it
  // (staging report, S19): it used to promise a notification that push,
  // not set up, could never send.
  const t = await getT();
  let reached: boolean | undefined;
  try {
    const chat = await api<{ customer_gets_push?: boolean }>(`/admin/support/chats/${id}/messages`, {
      method: "POST",
      body: { body, canned_reply_id: uuid(canned) ? canned : null },
    });
    reached = chat?.customer_gets_push;
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }
    return { ok: false, message: t("ops.failed") };
  }

  revalidatePath(`/support/chats/${id}`);

  return { ok: true, message: t(reached === true ? "chat.sent" : "chat.sentNoPush") };
}

export async function closeChat(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "chat");
  if (!uuid(id)) return refuse("ops.failed");
  return send(`/admin/support/chats/${id}/close`, "POST", { outcome: text(form, "outcome"), note: optional(form, "note") }, "chat.closed", ["/support/chats", `/support/chats/${id}`]);
}

/** Goodwill points from the chat: the goodwill endpoint and its limits. */
export async function chatCredit(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const customer = text(form, "customer");
  const points = whole(form, "points");
  const reason = text(form, "reason");
  const reasonCode = text(form, "reason_code");
  if (!uuid(customer) || points === null || points < 1) return refuse("chat.pointsNeeded");
  // The API needs the reason code the customer sees, not only the words:
  // without it every gift from a chat was refused (QA S3).
  if (!isGoodwillReason(reasonCode)) return refuse("customers.goodwillReasonCodeMissing");
  if (reason.length < 5) return refuse("chat.reasonNeeded");

  return send(
    `/admin/customers/${customer}/goodwill`,
    "POST",
    { points, reason, reason_code: reasonCode },
    "chat.creditGiven",
    [`/support/chats/${text(form, "chat")}`],
    true,
  );
}

/** Give an order's payment back, within the support limit. */
export async function chatRefund(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const order = text(form, "order");
  const reason = text(form, "reason");
  const chat = text(form, "chat");
  if (!uuid(order)) return refuse("ops.failed");
  if (reason.length < 5) return refuse("chat.reasonNeeded");

  return send(`/admin/orders/${order}/support-refund`, "POST", { reason, chat_id: uuid(chat) ? chat : null }, "chat.refundRequested", [`/support/chats/${chat}`], true);
}

/**
 * Cancel and refund from the order page (portal redesign, Dec 2026): a reason
 * the customer reads, who pays, and a note. A paid order is refunded by the
 * usual automatic refund.
 */
export async function cancelOrder(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const order = text(form, "order");
  const note = text(form, "note");
  const reason = text(form, "reason_code");
  const whoPays = text(form, "who_pays");
  if (!uuid(order)) return refuse("ops.failed");
  if (note.length < 5) return refuse("cancel.noteNeeded");
  const reasons = ["operations", "item_unavailable", "kitchen_closed", "too_busy", "customer_asked", "no_driver"];
  const partReasons = ["item_missing", "wrong_item", "food_quality", "arrived_late", "goodwill"];
  if (!(reasons.includes(reason) || (text(form, "how_much") === "part" && partReasons.includes(reason)))) return refuse("cancel.reasonNeeded");
  if (!["tastylife", "restaurant", "driver"].includes(whoPays)) return refuse("cancel.whoPaysNeeded");

  const t = await getT();
  const part = text(form, "how_much") === "part";
  const amount = Number(text(form, "amount_minor"));
  if (part && !(Number.isInteger(amount) && amount > 0)) return refuse("cancel.partNeeded");
  const body = part ? { reason_code: reason, who_pays: whoPays, note, how_much: "part", amount_minor: amount } : { reason_code: reason, who_pays: whoPays, note };
  const path = `/admin/orders/${order}/cancel`;
  let answer: { pending_approval?: boolean } | null;
  try {
    answer = await api<{ pending_approval?: boolean }>(path, { method: "POST", body, idempotencyKey: keyFor(path, body) });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }
    return { ok: false, message: t("ops.failed") };
  }
  for (const p of [`/orders/${order}`, "/orders", "/refunds"]) revalidatePath(p);
  // Above the limit: waiting for a second administrator on the Refunds page.
  return { ok: true, message: t(answer?.pending_approval ? "cancel.sentForApproval" : part ? "cancel.partDone" : "cancel.done") };
}

/** A second administrator approves a cancel above the limit: the order is cancelled and refunded. */
export async function approveCancel(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "request");
  if (!uuid(id)) return refuse("ops.failed");
  return send(`/admin/cancel-requests/${id}/approve`, "POST", {}, "cancel.approved", ["/refunds", "/orders"], true);
}

export async function rejectCancel(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "request");
  const note = text(form, "note");
  if (!uuid(id)) return refuse("ops.failed");
  if (note.length < 5) return refuse("cancel.noteNeeded");
  return send(`/admin/cancel-requests/${id}/reject`, "POST", { note }, "cancel.rejected", ["/refunds"]);
}

export async function saveCannedReply(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "reply");
  const body = { title: text(form, "title"), body_en: text(form, "body_en"), body_fr: text(form, "body_fr"), ...moreLanguages(form, ["body"]) };
  return uuid(id)
    ? send(`/admin/support/canned-replies/${id}`, "PATCH", { ...body, active: checked(form, "active") }, "chat.cannedSaved", ["/support/chats"])
    : send("/admin/support/canned-replies", "POST", body, "chat.cannedSaved", ["/support/chats"]);
}

// --- Vouchers -------------------------------------------------------------------

function voucherRules(form: FormData): Record<string, unknown> {
  const kind = text(form, "kind") === "fixed" ? "fixed" : "percent";
  const percent = Number(text(form, "percent").replace(",", "."));
  const funded = text(form, "funded_by") || "platform";

  return {
    kind,
    percent_bps: kind === "percent" && Number.isFinite(percent) ? Math.round(percent * 100) : null,
    amount_minor: kind === "fixed" ? minor(form, "amount") : null,
    currency: text(form, "currency") || "CDF",
    min_subtotal_minor: minor(form, "min_subtotal"),
    max_discount_minor: minor(form, "max_discount"),
    starts_at: kinshasa(optional(form, "starts_at")) ?? new Date().toISOString(),
    ends_at: kinshasa(optional(form, "ends_at")),
    first_order_only: checked(form, "first_order_only"),
    max_previous_orders: whole(form, "max_previous_orders"),
    lapsed_days: whole(form, "lapsed_days"),
    budget_minor: minor(form, "budget"),
    funded_by: funded,
    restaurant_share_bps: funded === "shared" ? Math.round(Number(text(form, "restaurant_share").replace(",", ".")) * 100) || null : null,
    restaurant_id: uuid(text(form, "restaurant_id")) ? text(form, "restaurant_id") : null,
    city_id: uuid(text(form, "city_id")) ? text(form, "city_id") : null,
  };
}

export async function createVoucher(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  // Every code is made here now (staging report, S21), including one shown
  // to every customer in the app or given to one customer only.
  const customer = text(form, "customer_id");
  if (customer !== "" && !uuid(customer)) return refuse("ops.customerIdInvalid");
  const advertised = checked(form, "advertised");
  if (customer !== "" && advertised) return refuse("ops.advertisedForOneCustomer");

  return send(
    "/admin/vouchers",
    "POST",
    {
      ...voucherRules(form),
      code: text(form, "code"),
      max_uses_total: whole(form, "max_uses_total"),
      max_uses_per_customer: whole(form, "max_uses_per_customer") ?? 1,
      advertised,
      customer_id: customer === "" ? null : customer,
    },
    "vch.created",
    ["/vouchers"],
    true,
  );
}

export async function createVoucherBatch(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  return send(
    "/admin/vouchers/batches",
    "POST",
    { ...voucherRules(form), name: text(form, "name"), prefix: text(form, "prefix"), quantity: whole(form, "quantity") },
    "vch.batchCreated",
    ["/vouchers"],
    true,
  );
}

export async function closeVoucherBatch(_s: OperationResult | null, form: FormData): Promise<OperationResult> {
  const id = text(form, "batch");
  const reason = text(form, "reason");
  if (!uuid(id)) return refuse("ops.failed");
  if (reason.length < 3) return refuse("lmap.reasonNeeded");
  return send(`/admin/vouchers/batches/${id}/close`, "POST", { reason }, "vch.batchClosed", ["/vouchers"]);
}
