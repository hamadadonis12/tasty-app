"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";

import { addMember, removeMember, type ActionResult } from "@/lib/actions";
import { useT } from "./i18n";
import { Notice } from "./sheet";

export function AddMemberForm() {
  const t = useT();
  const router = useRouter();
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <form
      className="flex flex-col gap-4"
      onSubmit={async (event) => {
        event.preventDefault();
        const formElement = event.currentTarget;
        const form = new FormData(formElement);
        setPending(true);
        const answer = await addMember(String(form.get("name") ?? "").trim(), String(form.get("email") ?? "").trim(), String(form.get("role") ?? "dispatcher"));
        setResult(answer);
        setPending(false);
        if (answer.ok) {
          formElement.reset();
          router.refresh();
        }
      }}
    >
      <label className="field">
        {t("team.name")}
        <input name="name" className="input" required maxLength={120} />
      </label>
      <label className="field">
        {t("team.email")}
        <input name="email" type="email" className="input" required maxLength={190} />
      </label>
      <label className="field">
        {t("team.role")}
        <select name="role" className="input" defaultValue="dispatcher">
          <option value="dispatcher">{t("role.dispatcher")}</option>
          <option value="owner">{t("role.owner")}</option>
        </select>
      </label>
      <Notice result={result} />
      <button type="submit" className="btn btn-primary" disabled={pending}>
        {pending ? t("common.saving") : t("team.addSubmit")}
      </button>
    </form>
  );
}

export function RemoveMember({ id, name }: { id: number; name: string }) {
  const t = useT();
  const router = useRouter();
  const [result, setResult] = useState<ActionResult | null>(null);

  return (
    <span className="inline-flex flex-col items-end gap-1">
      <button
        type="button"
        className="btn btn-sm btn-danger"
        onClick={async () => {
          if (!window.confirm(t("team.removeConfirm", { name }))) return;
          const answer = await removeMember(id);
          setResult(answer.ok ? null : answer);
          router.refresh();
        }}
      >
        {t("team.remove")}
      </button>
      <Notice result={result} />
    </span>
  );
}
