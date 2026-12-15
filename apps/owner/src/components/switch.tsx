"use client";

/**
 * An on/off switch with its name for screen readers. 40 px tall touch area,
 * basil when on. The label is the accessible name; `children` is shown beside
 * it when given.
 */
export function Switch({
  checked,
  onChange,
  label,
  disabled = false,
  children,
}: {
  checked: boolean;
  onChange: (next: boolean) => void;
  label: string;
  disabled?: boolean;
  children?: React.ReactNode;
}) {
  return (
    <button
      type="button"
      role="switch"
      aria-checked={checked}
      aria-label={label}
      disabled={disabled}
      onClick={() => onChange(!checked)}
      className="group inline-flex min-h-10 items-center gap-2 rounded-control px-1 text-sm disabled:opacity-50"
    >
      <span
        aria-hidden="true"
        className={`relative inline-flex h-6 w-10 shrink-0 items-center rounded-full border transition-colors motion-reduce:transition-none ${
          checked ? "border-success bg-success" : "border-line-strong bg-muted"
        }`}
      >
        <span
          className={`absolute h-[1.125rem] w-[1.125rem] rounded-full bg-surface shadow-[0_1px_2px_rgb(23_32_27/0.3)] transition-transform motion-reduce:transition-none ${
            checked ? "translate-x-[1.125rem]" : "translate-x-[0.1875rem]"
          }`}
        />
      </span>
      {children}
    </button>
  );
}
