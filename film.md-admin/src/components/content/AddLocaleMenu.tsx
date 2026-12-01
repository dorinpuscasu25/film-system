import { useEffect, useMemo, useRef, useState } from "react";
import { PlusIcon } from "lucide-react";
import { Button } from "../ui/button";
import { Input } from "../ui/input";
import type { SelectOption } from "../../types";

interface AddLocaleMenuProps {
  /** Languages that can still be added (ISO code + native name). */
  options: SelectOption[];
  disabled?: boolean;
  disabledReason?: string;
  onAdd: (locale: string) => void;
}

/** "+ Adaugă limbă": a searchable list of ISO language codes for one title. */
export function AddLocaleMenu({ options, disabled = false, disabledReason, onAdd }: AddLocaleMenuProps) {
  const [isOpen, setIsOpen] = useState(false);
  const [query, setQuery] = useState("");
  const containerRef = useRef<HTMLDivElement>(null);

  const filteredOptions = useMemo(() => {
    const needle = query.trim().toLowerCase();

    if (!needle) {
      return options;
    }

    return options.filter((option) => option.value.toLowerCase().includes(needle) || option.label.toLowerCase().includes(needle));
  }, [options, query]);

  useEffect(() => {
    if (!isOpen) {
      return;
    }

    function handlePointerDown(event: MouseEvent) {
      if (containerRef.current && !containerRef.current.contains(event.target as Node)) {
        setIsOpen(false);
      }
    }

    function handleKeyDown(event: KeyboardEvent) {
      if (event.key === "Escape") {
        setIsOpen(false);
      }
    }

    document.addEventListener("mousedown", handlePointerDown);
    document.addEventListener("keydown", handleKeyDown);

    return () => {
      document.removeEventListener("mousedown", handlePointerDown);
      document.removeEventListener("keydown", handleKeyDown);
    };
  }, [isOpen]);

  function choose(locale: string) {
    onAdd(locale);
    setIsOpen(false);
    setQuery("");
  }

  const isDisabled = disabled || options.length === 0;

  return (
    <div ref={containerRef} className="relative">
      <Button
        type="button"
        variant="outline"
        size="sm"
        disabled={isDisabled}
        title={disabled ? disabledReason : undefined}
        onClick={() => setIsOpen((current) => !current)}
        aria-expanded={isOpen}
        aria-haspopup="listbox"
      >
        <PlusIcon className="mr-1 h-4 w-4" />
        Adaugă limbă
      </Button>

      {isOpen ? (
        <div className="absolute right-0 z-30 mt-2 w-72 rounded-md border bg-background p-2 shadow-lg">
          <Input
            autoFocus
            value={query}
            placeholder="Caută: de, Deutsch, uk…"
            onChange={(event) => setQuery(event.target.value)}
            onKeyDown={(event) => {
              if (event.key === "Enter" && filteredOptions.length > 0) {
                event.preventDefault();
                choose(filteredOptions[0].value);
              }
            }}
          />
          <ul role="listbox" className="mt-2 max-h-64 overflow-y-auto">
            {filteredOptions.length === 0 ? (
              <li className="px-2 py-1.5 text-sm text-muted-foreground">Nicio limbă găsită.</li>
            ) : (
              filteredOptions.map((option) => (
                <li key={option.value}>
                  <button
                    type="button"
                    role="option"
                    aria-selected={false}
                    className="flex w-full items-center justify-between rounded-sm px-2 py-1.5 text-left text-sm hover:bg-muted"
                    onClick={() => choose(option.value)}
                  >
                    <span>{option.label}</span>
                    <span className="font-mono text-xs uppercase text-muted-foreground">{option.value}</span>
                  </button>
                </li>
              ))
            )}
          </ul>
        </div>
      ) : null}
    </div>
  );
}
