import { useEffect, useMemo, useState } from "react";
import DOMPurify from "dompurify";
import { useParams } from "react-router-dom";
import { getCmsPage, PublicCmsPage } from "../lib/storefront";
import { useLanguage } from "../contexts/LanguageContext";

export function CmsPage() {
  const { slug } = useParams<{ slug: string }>();
  const { currentLanguage } = useLanguage();
  const [page, setPage] = useState<PublicCmsPage | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!slug) {
      return;
    }

    const loadPage = async () => {
      try {
        window.scrollTo({ top: 0, left: 0, behavior: "auto" });
        setIsLoading(true);
        setError(null);
        const response = await getCmsPage(currentLanguage.code, slug);
        setPage(response);
        document.title = response.meta_title || response.title;

        const description = response.meta_description || response.excerpt || "";
        let metaDescription = document.querySelector<HTMLMetaElement>('meta[name="description"]');
        if (!metaDescription) {
          metaDescription = document.createElement("meta");
          metaDescription.name = "description";
          document.head.appendChild(metaDescription);
        }
        metaDescription.content = description;
      } catch (loadError) {
        setError(loadError instanceof Error ? loadError.message : "Pagina nu a putut fi încărcată.");
      } finally {
        setIsLoading(false);
      }
    };

    void loadPage();
  }, [currentLanguage.code, slug]);

  // The API already sanitizes CMS HTML; this is a second, client-side barrier.
  const safeContent = useMemo(() => {
    const fragment = DOMPurify.sanitize(page?.content || "", {
      USE_PROFILES: { html: true },
      FORBID_TAGS: ["style", "form", "iframe", "input", "button", "textarea", "select"],
      ADD_TAGS: ["oembed"],
      ADD_ATTR: ["url", "target"],
      RETURN_DOM_FRAGMENT: true,
    });
    // Imported tables also scroll within the article on small screens.
    fragment.querySelectorAll("table").forEach((table) => {
      if (table.parentElement?.classList.contains("cms-table-scroll")) return;
      const wrapper = document.createElement("div");
      wrapper.className = "cms-table-scroll";
      wrapper.tabIndex = 0;
      wrapper.setAttribute("role", "region");
      wrapper.setAttribute("aria-label", table.caption?.textContent || page?.title || "Tabel");
      table.replaceWith(wrapper);
      wrapper.appendChild(table);
    });
    const container = document.createElement("div");
    container.appendChild(fragment);
    return container.innerHTML;
  }, [page?.content, page?.title]);

  if (isLoading) {
    return <div className="container mx-auto px-4 pb-20 pt-32 text-gray-400 md:px-8">Se încarcă pagina...</div>;
  }

  if (error || !page) {
    return (
      <div className="container mx-auto px-4 pb-20 pt-32 md:px-8">
        <div className="rounded-lg border border-white/10 bg-surface p-6 text-gray-300">{error ?? "Pagina nu există."}</div>
      </div>
    );
  }

  return (
    <div className="container mx-auto max-w-4xl px-4 pb-20 pt-32 md:px-8">
      <article className="cms-content text-gray-200">
        <h1 className="mb-6 text-4xl font-bold text-white md:text-5xl">{page.title}</h1>
        {page.excerpt ? <p className="mb-8 text-lg leading-8 text-gray-400">{page.excerpt}</p> : null}
        <div className="cms-body" dangerouslySetInnerHTML={{ __html: safeContent }} />
      </article>
    </div>
  );
}
