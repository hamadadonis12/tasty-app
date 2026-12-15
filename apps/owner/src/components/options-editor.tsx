"use client";

import { useState, useTransition } from "react";

import {
  createOption,
  createOptionGroup,
  deleteItem,
  deleteOption,
  deleteOptionGroup,
  updateOption,
} from "@/lib/actions";
import { ErrorPanel, FieldError } from "@/components/ui";
import { PRICE_PROBLEM_KEYS, formatFrancs, priceProblem, toCentimes } from "@/lib/price-input";
import type { MenuItem, Modifier, ModifierGroup } from "@/lib/types";
import { useT } from "@/components/i18n-provider";

/**
 * A dish's choices - sizes, sauces, extras - and removing the dish
 * (audit NF-027). Owners only; staff see the choices read-only.
 */

type Result = { ok: boolean; message: string | null };

const INPUT = "min-h-10 rounded-control border px-3 text-sm";
const BUTTON = "min-h-10 rounded-control bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-40";
const LINK = "min-h-10 rounded-control px-2 text-sm font-medium text-ink-muted hover:bg-muted hover:text-ink disabled:opacity-40";

function useRun() {
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);

  function run(work: () => Promise<Result>, onDone?: () => void) {
    setError(null);
    startTransition(async () => {
      const result = await work();
      if (result.ok) onDone?.();
      else setError(result.message);
    });
  }

  return { pending, error, run };
}

function OptionRow({ branchId, option }: { branchId: string; option: Modifier }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const [francs, setFrancs] = useState(formatFrancs(option.price_delta_centimes));
  const centimes = toCentimes(francs);
  const issue = priceProblem(francs);
  const changed = issue === null && centimes !== null && centimes !== option.price_delta_centimes;

  return (
    <li className="space-y-1">
      <div className="flex flex-wrap items-center gap-2">
        <span className="min-w-0 flex-1">{option.name}</span>
        <label className="flex items-center gap-1">
          <span className="sr-only">{t("options.extraPriceOf", { option: option.name })}</span>
          <span className="text-black/65">+</span>
          <input
            inputMode="decimal"
            value={francs}
            aria-invalid={issue ? true : undefined}
            aria-describedby={issue ? `option-${option.id}-price-error` : undefined}
            onChange={(event) => setFrancs(event.target.value)}
            className={`${INPUT} w-24 text-right tabular-nums`}
          />
          <span className="text-black/65">FC</span>
        </label>
        <button
          type="button"
          disabled={!changed || pending}
          onClick={() => centimes !== null && run(() => updateOption(branchId, option.id, { price_delta_centimes: centimes }))}
          className={LINK}
        >
          {t("common.save")}
        </button>
        <button type="button" disabled={pending} onClick={() => run(() => deleteOption(branchId, option.id))} className={LINK}>
          {t("options.removeOption")}
        </button>
        <FieldError id={`option-${option.id}-price-error`} message={issue ? t(PRICE_PROBLEM_KEYS[issue]) : null} />
      </div>
      {error && <ErrorPanel title={t("options.failed")} detail={error} />}
    </li>
  );
}

function AddOption({ branchId, groupId }: { branchId: string; groupId: string }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const [name, setName] = useState("");
  const [francs, setFrancs] = useState("0");
  const centimes = toCentimes(francs);
  const issue = priceProblem(francs);

  return (
    <form
      className="flex flex-wrap items-center gap-2"
      onSubmit={(event) => {
        event.preventDefault();
        if (name.trim() === "" || issue !== null || centimes === null) return;
        run(() => createOption(branchId, groupId, { name: name.trim(), price_delta_centimes: centimes }), () => {
          setName("");
          setFrancs("0");
        });
      }}
    >
      <input
        aria-label={t("options.optionName")}
        placeholder={t("options.optionName")}
        value={name}
        maxLength={120}
        onChange={(event) => setName(event.target.value)}
        className={`${INPUT} min-w-0 flex-1`}
      />
      <label className="flex items-center gap-1">
        <span className="sr-only">{t("options.extraPrice")}</span>
        <span className="text-black/65">+</span>
        <input
          inputMode="decimal"
          value={francs}
          aria-invalid={issue ? true : undefined}
          aria-describedby={issue ? `add-option-${groupId}-price-error` : undefined}
          onChange={(event) => setFrancs(event.target.value)}
          className={`${INPUT} w-24 text-right tabular-nums`}
        />
        <span className="text-black/65">FC</span>
      </label>
      <button type="submit" disabled={pending || name.trim() === "" || issue !== null} className={BUTTON}>
        {t("options.addOption")}
      </button>
      <FieldError id={`add-option-${groupId}-price-error`} message={issue ? t(PRICE_PROBLEM_KEYS[issue]) : null} />
      {error && (
        <div className="w-full">
          <ErrorPanel title={t("options.failed")} detail={error} />
        </div>
      )}
    </form>
  );
}

function GroupBlock({ branchId, group, canEdit }: { branchId: string; group: ModifierGroup; canEdit: boolean }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const rule = group.max_select === 0
    ? t("options.ruleAtLeast", { min: group.min_select })
    : t("menu.choose", { min: group.min_select, max: group.max_select });

  return (
    <li className="space-y-2 rounded-control border border-line p-3">
      <div className="flex flex-wrap items-center gap-2">
        <p className="min-w-0 flex-1 font-medium">
          {group.name}
          <span className="block text-[0.8125rem] font-normal text-ink-subtle">
            {group.required ? t("menu.required") : t("menu.optional")}, {rule}
          </span>
        </p>
        {canEdit && (
          <button type="button" disabled={pending} onClick={() => run(() => deleteOptionGroup(branchId, group.id))} className={LINK}>
            {t("options.removeGroup")}
          </button>
        )}
      </div>

      {canEdit ? (
        <>
          <ul className="space-y-2">
            {group.modifiers.map((option) => (
              <OptionRow key={option.id} branchId={branchId} option={option} />
            ))}
          </ul>
          <AddOption branchId={branchId} groupId={group.id} />
        </>
      ) : (
        <p className="text-black/65">{group.modifiers.map((m) => m.name).join(", ")}</p>
      )}

      {error && <ErrorPanel title={t("options.failed")} detail={error} />}
    </li>
  );
}

function AddGroup({ branchId, itemId }: { branchId: string; itemId: string }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const [name, setName] = useState("");
  const [required, setRequired] = useState(false);
  const [max, setMax] = useState("1");
  const maxNumber = Number(max);

  return (
    <form
      className="space-y-3 rounded-control border border-dashed border-line-strong p-3"
      onSubmit={(event) => {
        event.preventDefault();
        if (name.trim() === "" || !Number.isInteger(maxNumber)) return;
        run(
          () => createOptionGroup(branchId, itemId, { name: name.trim(), required, min_select: required ? 1 : 0, max_select: maxNumber }),
          () => {
            setName("");
            setRequired(false);
            setMax("1");
          },
        );
      }}
    >
      <p className="text-sm font-semibold">{t("options.newGroup")}</p>
      <div className="flex flex-wrap items-center gap-3">
        <input
          aria-label={t("options.groupName")}
          placeholder={t("options.groupName")}
          value={name}
          maxLength={120}
          onChange={(event) => setName(event.target.value)}
          className={`${INPUT} min-w-0 flex-1`}
        />
        <label className="flex min-h-10 items-center gap-2 text-sm">
          <input type="checkbox" checked={required} onChange={(event) => setRequired(event.target.checked)} />
          {t("options.mustChoose")}
        </label>
        <label className="flex items-center gap-2 text-sm">
          {t("options.upTo")}
          <input
            inputMode="numeric"
            value={max}
            onChange={(event) => setMax(event.target.value.replace(/[^\d]/g, ""))}
            className={`${INPUT} w-16 text-right`}
          />
        </label>
      </div>
      <p className="text-xs text-black/65">{t("options.upToHint")}</p>
      {error && <ErrorPanel title={t("options.failed")} detail={error} />}
      <button type="submit" disabled={pending || name.trim() === ""} className={BUTTON}>
        {t("options.addGroup")}
      </button>
    </form>
  );
}

export function OptionsEditor({
  branchId,
  item,
  canEdit,
  withRemove = true,
}: {
  branchId: string;
  item: MenuItem;
  canEdit: boolean;
  /** The dish's side sheet shows "Remove this dish" at its own foot instead. */
  withRemove?: boolean;
}) {
  const t = useT();
  const { error } = useRun();

  if (!canEdit && item.modifier_groups.length === 0) return null;

  return (
    <div className="space-y-3 text-sm">
      {item.modifier_groups.length > 0 ? (
        <ul className="space-y-2">
          {item.modifier_groups.map((group) => (
            <GroupBlock key={group.id} branchId={branchId} group={group} canEdit={canEdit} />
          ))}
        </ul>
      ) : (
        <p className="text-ink-muted">{t("options.none")}</p>
      )}

      {canEdit && <AddGroup branchId={branchId} itemId={item.id} />}

      {canEdit && withRemove && <RemoveDish branchId={branchId} item={item} />}

      {error && <ErrorPanel title={t("options.failed")} detail={error} />}
    </div>
  );
}

/** Taking a dish off the menu of every branch, asked on the page first. */
export function RemoveDish({ branchId, item }: { branchId: string; item: MenuItem }) {
  const t = useT();
  const { pending, error, run } = useRun();
  const [confirmRemove, setConfirmRemove] = useState(false);

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center gap-2">
        {confirmRemove ? (
          <>
            <button
              type="button"
              disabled={pending}
              onClick={() => run(() => deleteItem(branchId, item.id))}
              className="min-h-10 rounded-control bg-danger px-4 text-sm font-semibold text-surface disabled:opacity-40"
            >
              {t("options.removeDishConfirm", { item: item.name })}
            </button>
            <button type="button" onClick={() => setConfirmRemove(false)} className={LINK}>
              {t("common.cancel")}
            </button>
          </>
        ) : (
          <button
            type="button"
            onClick={() => setConfirmRemove(true)}
            className="min-h-10 rounded-control border border-red-300 bg-surface px-3 text-sm font-medium text-danger hover:bg-danger-soft"
          >
            {t("options.removeDish")}
          </button>
        )}
      </div>
      <p className="text-[0.8125rem] text-ink-subtle">{t("options.removeDishHint")}</p>
      {error && <ErrorPanel title={t("options.failed")} detail={error} />}
    </div>
  );
}
