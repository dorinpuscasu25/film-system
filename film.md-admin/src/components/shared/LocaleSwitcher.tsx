import { XIcon } from "lucide-react";
import { AddLocaleMenu } from "../content/AddLocaleMenu";
import type { SelectOption } from "../../types";
import { cn } from "../../lib/utils";

export const BASE_LOCALES = ["ro", "ru", "en"] as const;

interface LocaleSwitcherProps {
  /** The language whose texts are being edited. */
  active: string;
  onActiveChange: (locale: string) => void;
  /** This element's own extra languages (beyond ro/ru/en), in the order they were added. */
  extraLocales: string[];
  /** Every language that can be added (ISO code + native name), from the API. */
  options: SelectOption[];
  max?: number;
  onAdd: (locale: string) => void;
  /** Removing a language drops its texts on save; the caller asks for confirmation. */
  onRemove: (locale: string) => void;
  /** Languages with a validation error get a red dot. */
  errorLocales?: string[];
  className?: string;
}

/**
 * RO · RU · EN, then the element's extra languages (each removable) and "+ Adaugă limbă": the same
 * language bar for taxonomies, menus, CMS pages, home sections and SEO, as on titles.
 */
export function LocaleSwitcher({
  active, onActiveChange, extraLocales, options, max = 10, onAdd, onRemove, errorLocales = [], className,
}: LocaleSwitcherProps) {
  const labelOf = (code: string) => options.find((option) => option.value === code)?.label ?? code.toUpperCase();
  const available = options.filter((option) => !extraLocales.includes(option.value) && !(BASE_LOCALES as readonly string[]).includes(option.value));
  const full = extraLocales.length >= max;

  const pill = (code: string, extra: boolean) => (
    <div
      key={code}
      className={cn(
        "inline-flex items-center rounded-md border text-sm transition",
        active === code ? "border-foreground bg-foreground text-background" : "bg-background text-muted-foreground hover:border-foreground/40 hover:text-foreground",
      )}
    >
      <button
        type="button"
        onClick={() => onActiveChange(code)}
        aria-pressed={active === code}
        title={extra ? labelOf(code) : undefined}
        className="relative px-3 py-1 font-medium uppercase"
      >
        {code}
        {errorLocales.includes(code) ? <span className="absolute right-1 top-1 h-1.5 w-1.5 rounded-full bg-red-500" /> : null}
      </button>
      {extra ? (
        <button
          type="button"
          onClick={() => {
            if (window.confirm(`Ștergi limba ${labelOf(code)} (${code.toUpperCase()})? Textele ei se elimină la salvare.`)) onRemove(code);
          }}
          className={cn("border-l px-1.5 py-1", active === code ? "border-background/30" : "")}
          aria-label={`Șterge limba ${code.toUpperCase()}`}
          title="Șterge limba"
        >
          <XIcon className="h-3 w-3" />
        </button>
      ) : null}
    </div>
  );

  return (
    <div className={cn("flex flex-wrap items-center gap-2", className)}>
      {BASE_LOCALES.map((code) => pill(code, false))}
      {extraLocales.length > 0 ? <span className="mx-1 h-5 w-px bg-border" aria-hidden /> : null}
      {extraLocales.map((code) => pill(code, true))}
      <AddLocaleMenu
        options={available}
        disabled={full}
        disabledReason={`Se pot adăuga cel mult ${max} limbi suplimentare.`}
        onAdd={(code) => {
          onAdd(code);
          onActiveChange(code);
        }}
      />
    </div>
  );
}

/** Adds a language code once. */
export function withLocale(list: string[], code: string): string[] {
  return list.includes(code) ? list : [...list, code];
}

/** Removes a language and its texts from a set of localized fields. */
export function withoutLocale<T extends Record<string, unknown>>(texts: T, code: string): T {
  const next = { ...texts };
  delete next[code];
  return next;
}
