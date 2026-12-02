/**
 * The "F" mark from the filmoteca.md logo, cut from the brand render with a
 * transparent background (public/brand-mark.png). Size it with a height class
 * (e.g. `h-[1.3em]`); the width follows.
 */
export function BrandMark({ className = '' }: { className?: string }) {
  return (
    <img
      src="/brand-mark.png"
      alt=""
      aria-hidden="true"
      draggable={false}
      className={`inline-block w-auto shrink-0 select-none ${className}`}
    />
  );
}

/** Mark + "filmoteca.md" wordmark, as used in the header and other titles. */
export function BrandLogo({ markClassName = 'h-[1.3em]' }: { markClassName?: string }) {
  return (
    <span className="inline-flex items-center gap-[0.3em]">
      <BrandMark className={markClassName} />
      <span>
        filmoteca<span className="text-accent">.</span>md
      </span>
    </span>
  );
}
