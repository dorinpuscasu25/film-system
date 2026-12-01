import { useEffect, useState } from "react";
import { motion } from "framer-motion";
import { useLanguage } from "../contexts/LanguageContext";
import type { Movie } from "../types";

/** The site languages' own names, for the first button of the switch. */
const SITE_LANGUAGE_NAMES: Record<string, string> = {
  ro: "Română",
  ru: "Русский",
  en: "English",
};

interface MovieDescriptionProps {
  movie: Movie;
}

/**
 * The detail page's description. When the title has texts in extra languages (beyond the
 * site's ro/ru/en), a "Read the description in" switch shows them; a missing field falls
 * back to the text in the site language.
 */
export function MovieDescription({ movie }: MovieDescriptionProps) {
  const { currentLanguage, t } = useLanguage();
  const [selectedLocale, setSelectedLocale] = useState<string | null>(null);
  const extraTranslations = movie.extraTranslations ?? [];
  const selected = extraTranslations.find((translation) => translation.locale === selectedLocale) ?? null;

  // Another title (or a title without that language) starts on the site language.
  useEffect(() => {
    setSelectedLocale(null);
  }, [movie.id]);

  const description = selected?.description || selected?.shortDescription || movie.description;
  const descriptionLocale = selected && (selected.description || selected.shortDescription) ? selected.locale : currentLanguage.code;

  return (
    <motion.div initial={{ opacity: 0 }} animate={{ opacity: 1 }} className="max-w-3xl">
      {extraTranslations.length > 0 ? (
        <div className="mb-6 flex flex-wrap items-center gap-2 text-sm" role="group" aria-label={t("movie.read_description_in")}>
          <span className="mr-1 text-gray-400">{t("movie.read_description_in")}</span>
          <LanguageButton
            label={SITE_LANGUAGE_NAMES[currentLanguage.code] ?? currentLanguage.name}
            lang={currentLanguage.code}
            isActive={selected === null}
            onClick={() => setSelectedLocale(null)}
          />
          {extraTranslations.map((translation) => (
            <LanguageButton
              key={translation.locale}
              label={translation.label}
              lang={translation.locale}
              isActive={selected?.locale === translation.locale}
              onClick={() => setSelectedLocale(translation.locale)}
            />
          ))}
        </div>
      ) : null}

      {selected?.title ? (
        <h2 lang={selected.locale} className="mb-1 text-2xl font-bold text-white">
          {selected.title}
        </h2>
      ) : null}
      {selected?.tagline ? (
        <p lang={selected.locale} className="mb-4 text-base italic text-gray-400">
          {selected.tagline}
        </p>
      ) : null}
      <div lang={descriptionLocale} className="text-lg leading-relaxed text-gray-300">
        {description}
      </div>
    </motion.div>
  );
}

function LanguageButton({ label, lang, isActive, onClick }: { label: string; lang: string; isActive: boolean; onClick: () => void }) {
  return (
    <button
      type="button"
      lang={lang}
      aria-pressed={isActive}
      onClick={onClick}
      className={`rounded-full border px-3 py-1 transition-colors ${
        isActive
          ? "border-accent bg-accent/15 text-white"
          : "border-white/15 text-gray-400 hover:border-white/40 hover:text-white"
      }`}
    >
      {label}
    </button>
  );
}
