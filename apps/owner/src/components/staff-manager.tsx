"use client";

import { useState, useTransition } from "react";

import { addStaff, removeStaff, resendStaffInvitation, setStaffBranches } from "@/lib/actions";
import { shortDateTime } from "@/lib/format";
import type { StaffMember } from "@/lib/types";
import { ErrorPanel, Pill } from "@/components/ui";
import { useLocale, useT } from "@/components/i18n-provider";

type Branch = { id: string; name: string };

const INPUT = "min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm";
const BUTTON = "min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-40";

/** Branch choice: none ticked means every branch. */
function BranchPicker({
  branches,
  chosen,
  onChange,
  idPrefix,
}: {
  branches: Branch[];
  chosen: string[];
  onChange: (ids: string[]) => void;
  idPrefix: string;
}) {
  const t = useT();

  return (
    <fieldset className="flex flex-wrap gap-3 text-sm">
      <legend className="sr-only">{t("staff.branches")}</legend>
      {branches.map((branch) => (
        <label key={branch.id} htmlFor={`${idPrefix}-${branch.id}`} className="flex min-h-11 items-center gap-2">
          <input
            id={`${idPrefix}-${branch.id}`}
            type="checkbox"
            checked={chosen.includes(branch.id)}
            onChange={(event) =>
              onChange(event.target.checked ? [...chosen, branch.id] : chosen.filter((id) => id !== branch.id))
            }
            className="h-5 w-5"
          />
          {branch.name}
        </label>
      ))}
      <span className="self-center text-ink-muted">{chosen.length === 0 ? t("staff.everyBranch") : ""}</span>
    </fieldset>
  );
}

function MemberRow({ restaurantId, branches, member }: { restaurantId: string; branches: Branch[]; member: StaffMember }) {
  const t = useT();
  const locale = useLocale();
  const [resent, setResent] = useState(false);
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [chosen, setChosen] = useState(member.branches.map((b) => b.id));
  const [confirmRemove, setConfirmRemove] = useState(false);
  const isOwner = member.role === "owner";
  const original = member.branches.map((b) => b.id).sort().join(",");
  const dirty = chosen.slice().sort().join(",") !== original;

  function run(work: () => Promise<{ ok: boolean; message: string | null }>) {
    setError(null);
    startTransition(async () => {
      const result = await work();
      if (!result.ok) setError(result.message);
    });
  }

  const [editing, setEditing] = useState(false);
  const initials = member.name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase())
    .join("");
  const where = isOwner || member.branches.length === 0 ? t("staff.allBranches") : member.branches.map((b) => b.name).join(", ");

  return (
    <li className="py-3">
      <div className="flex flex-wrap items-center gap-3">
        <span
          aria-hidden="true"
          className={`inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-sm font-extrabold ${isOwner ? "bg-brand-soft text-brand-text" : "bg-success-soft text-success"}`}
        >
          {initials || "?"}
        </span>
        <span className="min-w-0 flex-1">
          <span className="block truncate font-extrabold text-ink">{member.name}</span>
          <span className="block truncate text-xs text-ink-muted">
            {member.signed_in
              ? [member.email, member.last_active_at ? t("staff.lastActive", { when: shortDateTime(member.last_active_at, locale) }) : null].filter(Boolean).join(" · ")
              : [member.email, t("staff.notSignedIn")].join(" · ")}
          </span>
        </span>
        {!isOwner && !member.signed_in && !member.suspended && (
          <button
            type="button"
            disabled={pending || resent}
            onClick={() =>
              run(async () => {
                const result = await resendStaffInvitation(restaurantId, member.id);
                if (result.ok) setResent(true);
                return result;
              })
            }
            className="min-h-9 rounded-control border border-line-strong bg-surface px-3 text-sm font-bold hover:bg-muted disabled:opacity-60"
          >
            {resent ? t("staff.resent") : t("staff.resend")}
          </button>
        )}
        {member.suspended && <Pill tone="bad">{t("staff.suspended")}</Pill>}
        <span
          className={`rounded-full px-2.5 py-0.5 text-xs font-bold ${isOwner ? "bg-[#141414] text-snow" : "bg-muted text-ink"}`}
        >
          {isOwner ? t("staff.owner") : t("staff.staff")}
        </span>
        <span className="hidden w-32 truncate text-right text-sm text-ink-muted sm:block">{where}</span>
        {isOwner ? (
          <span aria-hidden="true" className="w-[4.75rem]" />
        ) : (
          <button
            type="button"
            aria-expanded={editing}
            onClick={() => setEditing((v) => !v)}
            className="min-h-9 w-[4.75rem] rounded-control border border-line-strong bg-surface px-3 text-sm font-bold hover:bg-muted"
          >
            {editing ? t("common.cancel") : t("staff.change")}
          </button>
        )}
      </div>

      {isOwner ? null : (
        editing && (
        <div className="mt-3 space-y-3 rounded-xl bg-muted/60 p-3 pl-[3.25rem]">
          <BranchPicker branches={branches} chosen={chosen} onChange={setChosen} idPrefix={`m-${member.id}`} />
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              disabled={!dirty || pending}
              onClick={() => run(() => setStaffBranches(restaurantId, member.id, chosen))}
              className={BUTTON}
            >
              {pending ? t("common.saving") : t("common.save")}
            </button>
            {confirmRemove ? (
              <>
                <button
                  type="button"
                  disabled={pending}
                  onClick={() => run(() => removeStaff(restaurantId, member.id))}
                  className="min-h-11 rounded-xl bg-danger px-4 text-sm font-semibold text-snow disabled:opacity-40"
                >
                  {t("staff.removeConfirm", { name: member.name })}
                </button>
                <button type="button" onClick={() => setConfirmRemove(false)} className="min-h-11 px-3 text-sm underline">
                  {t("common.cancel")}
                </button>
              </>
            ) : (
              <button type="button" onClick={() => setConfirmRemove(true)} className="min-h-11 px-3 text-sm font-semibold text-danger">
                {t("staff.remove")}
              </button>
            )}
          </div>
        </div>
        )
      )}

      {error && <ErrorPanel title={t("staff.saveFailed")} detail={error} />}
    </li>
  );
}

export function StaffManager({ restaurantId, branches, members }: { restaurantId: string; branches: Branch[]; members: StaffMember[] }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [chosen, setChosen] = useState<string[]>([]);
  const ready = name.trim() !== "" && /\S+@\S+\.\S+/.test(email.trim());
  const [inviting, setInviting] = useState(false);

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between gap-3">
        <p className="text-sm font-bold text-ink-muted">{t("staff.peopleCount", { count: members.length })}</p>
        <button
          type="button"
          aria-expanded={inviting}
          onClick={() => setInviting((v) => !v)}
          className="inline-flex min-h-11 items-center rounded-control bg-primary px-4 text-sm font-bold text-on-primary hover:bg-primary-hover"
        >
          {t("staff.inviteButton")}
        </button>
      </div>
      {members.length === 0 ? (
        <p className="text-sm text-ink-muted">{t("staff.none")}</p>
      ) : (
        <ul className="divide-y divide-line">
          {members.map((member) => (
            <MemberRow key={member.id} restaurantId={restaurantId} branches={branches} member={member} />
          ))}
        </ul>
      )}

      {(inviting || notice) && (
      <form
        className="space-y-2 rounded-xl border border-line bg-muted/60 p-4"
        onSubmit={(event) => {
          event.preventDefault();
          if (!ready) return;
          setError(null);
          setNotice(null);
          startTransition(async () => {
            const result = await addStaff(restaurantId, { name: name.trim(), email: email.trim(), branch_ids: chosen });
            if (result.ok) {
              setNotice(t("staff.invited", { email: email.trim() }));
              setName("");
              setEmail("");
              setChosen([]);
            } else {
              setError(result.message);
            }
          });
        }}
      >
        <h3 className="text-sm font-semibold">{t("staff.add")}</h3>
        <div className="flex flex-wrap gap-2">
          <input
            aria-label={t("staff.name")}
            placeholder={t("staff.name")}
            value={name}
            maxLength={120}
            onChange={(event) => setName(event.target.value)}
            className={`${INPUT} min-w-0 flex-1`}
          />
          <input
            aria-label={t("staff.email")}
            placeholder={t("staff.email")}
            type="email"
            value={email}
            maxLength={190}
            onChange={(event) => setEmail(event.target.value)}
            className={`${INPUT} min-w-0 flex-1`}
          />
        </div>
        <BranchPicker branches={branches} chosen={chosen} onChange={setChosen} idPrefix={`new-${restaurantId}`} />
        {error && <ErrorPanel title={t("staff.saveFailed")} detail={error} />}
        {notice && (
          <p role="status" className="rounded-xl bg-success-soft px-3 py-2 text-sm text-success">
            {notice}
          </p>
        )}
        <button type="submit" disabled={pending || !ready} className={BUTTON}>
          {pending ? t("common.saving") : t("staff.addButton")}
        </button>
      </form>
      )}
    </div>
  );
}
