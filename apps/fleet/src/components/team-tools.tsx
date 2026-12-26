"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";

import { addMember, changeRole, removeMember, type ActionResult } from "@/lib/actions";
import { useT } from "./i18n";
import { Notice, Sheet } from "./sheet";

const ROLES = ["dispatcher", "accountant", "owner"] as const;
type Role = (typeof ROLES)[number];

/** "Invite person": email, name and what they may see, each role with what it covers. */
export function InvitePersonButton() {
  const t = useT();
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [role, setRole] = useState<Role>("dispatcher");
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <>
      <button type="button" className="btn-ink" onClick={() => setOpen(true)}>
        {t("team.invite")}
      </button>
      <Sheet open={open} title={t("team.inviteTitle")} intro={t("team.intro")} onClose={() => { setOpen(false); setResult(null); }}>
        <form
          className="flex flex-col gap-3"
          onSubmit={async (event) => {
            event.preventDefault();
            const formElement = event.currentTarget;
            const form = new FormData(formElement);
            setPending(true);
            const answer = await addMember(String(form.get("name") ?? "").trim(), String(form.get("email") ?? "").trim(), role);
            setResult(answer);
            setPending(false);
            if (answer.ok) {
              formElement.reset();
              router.refresh();
            }
          }}
        >
          <label className="field">
            {t("team.email")}
            <input name="email" type="email" className="input" required maxLength={190} />
          </label>
          <label className="field">
            {t("team.name")}
            <input name="name" className="input" required maxLength={120} />
          </label>
          <fieldset className="m-0 flex flex-col gap-2 border-0 p-0">
            <legend className="field mb-1">{t("team.role")}</legend>
            {ROLES.map((r) => (
              <label key={r} className={`flex cursor-pointer items-start gap-3 rounded-[12px] border px-3 py-2.5 ${role === r ? "border-[var(--strong)]" : "border-[var(--kit-field-line)]"}`}>
                <input type="radio" name="role" value={r} checked={role === r} onChange={() => setRole(r)} className="mt-1 accent-[#141414]" />
                <span>
                  <span className="block text-[13px] font-bold text-[var(--strong)]">{t(`role.${r}`)}</span>
                  <span className="block text-[12px] text-[var(--kit-muted)]">{t(`team.scope.${r}`)}</span>
                </span>
              </label>
            ))}
          </fieldset>
          <Notice result={result} />
          <button type="submit" className="btn-ink" disabled={pending}>
            {pending ? t("common.saving") : t("team.sendInvite")}
          </button>
        </form>
      </Sheet>
    </>
  );
}

/** "Edit" beside a person: change their role, or take them off the portal. */
export function EditMember({ id, name, role: current, isMe }: { id: number; name: string; role: Role; isMe: boolean }) {
  const t = useT();
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [role, setRole] = useState<Role>(current);
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <>
      <button type="button" className="btn-quiet" onClick={() => setOpen(true)}>
        {t("shifts.edit")}
      </button>
      <Sheet open={open} title={name} onClose={() => { setOpen(false); setResult(null); }}>
        <div className="flex flex-col gap-2">
          {ROLES.map((r) => (
            <label key={r} className={`flex cursor-pointer items-start gap-3 rounded-[12px] border px-3 py-2.5 ${role === r ? "border-[var(--strong)]" : "border-[var(--kit-field-line)]"}`}>
              <input type="radio" checked={role === r} onChange={() => setRole(r)} className="mt-1 accent-[#141414]" />
              <span>
                <span className="block text-[13px] font-bold text-[var(--strong)]">{t(`role.${r}`)}</span>
                <span className="block text-[12px] text-[var(--kit-muted)]">{t(`team.scope.${r}`)}</span>
              </span>
            </label>
          ))}
          <Notice result={result} />
          <div className="mt-1 flex gap-2">
            {!isMe && (
              <button
                type="button"
                className="btn-quiet h40 text-[var(--pill-red)]"
                disabled={pending}
                onClick={async () => {
                  if (!window.confirm(t("team.removeConfirm", { name }))) return;
                  setPending(true);
                  const answer = await removeMember(id);
                  setPending(false);
                  setResult(answer.ok ? null : answer);
                  if (answer.ok) {
                    setOpen(false);
                    router.refresh();
                  }
                }}
              >
                {t("team.remove")}
              </button>
            )}
            <span className="flex-1" />
            <button
              type="button"
              className="btn-ink"
              disabled={pending || role === current}
              onClick={async () => {
                setPending(true);
                const answer = await changeRole(id, role);
                setPending(false);
                setResult(answer);
                if (answer.ok) router.refresh();
              }}
            >
              {pending ? t("common.saving") : t("common.save")}
            </button>
          </div>
        </div>
      </Sheet>
    </>
  );
}
