"use client";

import { useState, useTransition } from "react";

import { addStaff, removeStaff, setStaffBranches } from "@/lib/actions";
import type { StaffMember } from "@/lib/types";
import { ErrorPanel, Pill } from "@/components/ui";
import { useT } from "@/components/i18n-provider";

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
      <span className="self-center text-black/65">{chosen.length === 0 ? t("staff.everyBranch") : ""}</span>
    </fieldset>
  );
}

function MemberRow({ restaurantId, branches, member }: { restaurantId: string; branches: Branch[]; member: StaffMember }) {
  const t = useT();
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

  return (
    <li className="space-y-2 py-3">
      <div className="flex flex-wrap items-center gap-2">
        <span className="font-semibold">{member.name}</span>
        <span className="text-sm text-black/65">{member.email}</span>
        <Pill tone={isOwner ? "info" : "neutral"}>{isOwner ? t("staff.owner") : t("staff.staff")}</Pill>
        {member.suspended && <Pill tone="bad">{t("staff.suspended")}</Pill>}
      </div>

      {isOwner ? (
        <p className="text-sm text-black/65">{t("staff.ownerNote")}</p>
      ) : (
        <>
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
                  className="min-h-11 rounded-xl bg-red-700 px-4 text-sm font-semibold text-white disabled:opacity-40"
                >
                  {t("staff.removeConfirm", { name: member.name })}
                </button>
                <button type="button" onClick={() => setConfirmRemove(false)} className="min-h-11 px-3 text-sm underline">
                  {t("common.cancel")}
                </button>
              </>
            ) : (
              <button type="button" onClick={() => setConfirmRemove(true)} className="min-h-11 px-3 text-sm underline">
                {t("staff.remove")}
              </button>
            )}
          </div>
        </>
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

  return (
    <div className="space-y-4">
      {members.length === 0 ? (
        <p className="text-sm text-black/65">{t("staff.none")}</p>
      ) : (
        <ul className="divide-y divide-black/10">
          {members.map((member) => (
            <MemberRow key={member.id} restaurantId={restaurantId} branches={branches} member={member} />
          ))}
        </ul>
      )}

      <form
        className="space-y-2 rounded-xl bg-black/[0.03] p-3"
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
          <p role="status" className="rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-900">
            {notice}
          </p>
        )}
        <button type="submit" disabled={pending || !ready} className={BUTTON}>
          {pending ? t("common.saving") : t("staff.addButton")}
        </button>
      </form>
    </div>
  );
}
