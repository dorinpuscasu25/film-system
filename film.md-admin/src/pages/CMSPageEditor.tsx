import { useEffect, useMemo, useRef, useState } from "react";
import { ArrowLeftIcon, DatabaseIcon, SaveIcon, SearchIcon } from "lucide-react";
import { useNavigate } from "react-router-dom";
import { CKEditor } from "@ckeditor/ckeditor5-react";
import {
  Alignment,
  AutoImage,
  BlockQuote,
  Bold,
  ClassicEditor,
  Essentials,
  Font,
  GeneralHtmlSupport,
  Heading,
  Image,
  ImageCaption,
  ImageInsert,
  ImageResize,
  ImageStyle,
  ImageToolbar,
  ImageUpload,
  Italic,
  Link,
  List,
  MediaEmbed,
  Paragraph,
  PasteFromOffice,
  SourceEditing,
  Table,
  TableProperties,
  TableCellProperties,
  TableToolbar,
  Underline,
} from "ckeditor5";
import "ckeditor5/ckeditor5.css";
import { adminApi, CmsPagePayload, LocaleMap } from "../lib/api";
import { Button } from "../components/ui/button";
import { Card, CardContent } from "../components/ui/card";
import { Input } from "../components/ui/input";
import { Label } from "../components/ui/label";
import { Textarea } from "../components/ui/textarea";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "../components/ui/tabs";
import { LocaleSwitcher, withLocale, withoutLocale } from "../components/shared/LocaleSwitcher";

const LOCALES = ["ro", "ru", "en"];

type EditorForm = CmsPagePayload;

type UploadLoader = {
  file: Promise<File>;
};

class CmsUploadAdapter {
  constructor(private readonly loader: UploadLoader) {}

  async upload() {
    const file = await this.loader.file;
    const response = await adminApi.uploadCmsImage(file);
    return { default: response.url };
  }

  abort() {}
}

function CmsUploadPlugin(editor: { plugins: { get: (name: string) => { createUploadAdapter?: (loader: UploadLoader) => CmsUploadAdapter } } }) {
  editor.plugins.get("FileRepository").createUploadAdapter = (loader: UploadLoader) => new CmsUploadAdapter(loader);
}

function emptyLocaleMap(): LocaleMap {
  return { ro: "", ru: "", en: "" };
}

function normalizeLocaleMap(value?: LocaleMap, extra: string[] = []): LocaleMap {
  return [...LOCALES, ...extra].reduce<LocaleMap>((carry, locale) => {
    carry[locale] = value?.[locale] ?? "";
    return carry;
  }, {});
}

function slugify(value: string) {
  return value
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "");
}

const initialForm: EditorForm = {
  title: emptyLocaleMap(),
  slug: emptyLocaleMap(),
  status: "unpublished",
  excerpt: emptyLocaleMap(),
  content: emptyLocaleMap(),
  meta_title: emptyLocaleMap(),
  meta_description: emptyLocaleMap(),
  meta_keywords: emptyLocaleMap(),
  canonical_url: "",
  extra_locales: [],
};

/** Texts of a page that exist in its extra languages (the slug stays ro/ru/en: the site routes those). */
const EXTRA_FIELDS = ["title", "excerpt", "content", "meta_title", "meta_description", "meta_keywords"] as const;

export function CMSPageEditor({ pageId }: { pageId?: string }) {
  const navigate = useNavigate();
  const isNew = !pageId || pageId === "new";
  const [activeLocale, setActiveLocale] = useState("ro");
  const [extraOptions, setExtraOptions] = useState<Array<{ value: string; label: string }>>([]);
  const [maxExtra, setMaxExtra] = useState(10);
  const [form, setForm] = useState<EditorForm>(initialForm);
  const isExtraLocale = form.extra_locales.includes(activeLocale);
  const [isLoading, setIsLoading] = useState(!isNew);
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);
  const editorRef = useRef<ClassicEditor | null>(null);

  const editorConfig = useMemo(
    () => ({
      licenseKey: "GPL",
      extraPlugins: [CmsUploadPlugin],
      plugins: [
        Essentials,
        Paragraph,
        Heading,
        Bold,
        Italic,
        Underline,
        Font,
        Alignment,
        List,
        Link,
        BlockQuote,
        Table,
        TableProperties,
        TableCellProperties,
        TableToolbar,
        MediaEmbed,
        Image,
        ImageToolbar,
        ImageCaption,
        ImageStyle,
        ImageResize,
        ImageUpload,
        ImageInsert,
        AutoImage,
        SourceEditing,
        GeneralHtmlSupport,
        PasteFromOffice,
      ],
      toolbar: {
        items: [
          "undo",
          "redo",
          "|",
          "heading",
          "|",
          "fontSize",
          "fontColor",
          "fontBackgroundColor",
          "|",
          "bold",
          "italic",
          "underline",
          "|",
          "link",
          "insertImage",
          "mediaEmbed",
          "insertTable",
          "blockQuote",
          "|",
          "alignment",
          "bulletedList",
          "numberedList",
          "|",
          "sourceEditing",
        ],
        shouldNotGroupWhenFull: true,
      },
      image: {
        toolbar: ["imageTextAlternative", "toggleImageCaption", "imageStyle:inline", "imageStyle:block", "imageStyle:side", "resizeImage"],
      },
      table: {
        contentToolbar: ["tableColumn", "tableRow", "mergeTableCells", "tableProperties", "tableCellProperties"],
      },
      htmlSupport: {
        allow: [{
          name: /^(div|section|article|aside|p|span|a|strong|b|em|i|table|thead|tbody|tr|td|th|figure|figcaption|img|h[1-6]|ul|ol|li|blockquote|hr)$/,
          classes: [/^cms-[a-z0-9-]+$/, /^image(?:-inline|-style-[a-z-]+)?$/, "table", "text-tiny", "text-small", "text-big", "text-huge"],
          styles: ["color", "background", "background-color", "font-size", "font-weight", "font-style", "font-family", "line-height", "letter-spacing", "text-align", "text-decoration", "text-transform", "vertical-align", "white-space", "padding", "padding-top", "padding-right", "padding-bottom", "padding-left", "margin", "margin-top", "margin-right", "margin-bottom", "margin-left", "border", "border-top", "border-right", "border-bottom", "border-left", "border-color", "border-width", "border-style", "border-radius", "border-collapse", "border-spacing", "width", "max-width", "height", "max-height", "display", "gap", "row-gap", "column-gap", "grid-template-columns", "flex-wrap", "flex-direction", "flex", "align-items", "justify-content", "object-fit", "table-layout", "list-style-type"],
        }],
      },
    }),
    [],
  );

  // A new page reads the languages it can add from the pages list.
  useEffect(() => {
    if (!isNew) return;
    void adminApi.getPages().then((response) => {
      setExtraOptions(response.options.extra_locale_options ?? []);
      setMaxExtra(response.options.max_extra_locales ?? 10);
    }).catch(() => undefined);
  }, [isNew]);

  useEffect(() => {
    if (isNew || !pageId) {
      return;
    }

    const loadPage = async () => {
      try {
        setIsLoading(true);
        const response = await adminApi.getPage(Number(pageId));
        const extra = response.page.extra_locales ?? [];
        setExtraOptions(response.options.extra_locale_options ?? []);
        setMaxExtra(response.options.max_extra_locales ?? 10);
        setForm({
          title: normalizeLocaleMap(response.page.title_translations, extra),
          slug: normalizeLocaleMap(response.page.slug_translations),
          status: response.page.status,
          excerpt: normalizeLocaleMap(response.page.excerpt_translations, extra),
          content: normalizeLocaleMap(response.page.content_translations, extra),
          meta_title: normalizeLocaleMap(response.page.meta_title_translations, extra),
          meta_description: normalizeLocaleMap(response.page.meta_description_translations, extra),
          meta_keywords: normalizeLocaleMap(response.page.meta_keywords_translations, extra),
          canonical_url: response.page.canonical_url ?? "",
          extra_locales: extra,
        });
      } catch (loadError) {
        setError(loadError instanceof Error ? loadError.message : "Nu am putut încărca pagina.");
      } finally {
        setIsLoading(false);
      }
    };

    void loadPage();
  }, [isNew, pageId]);

  const updateLocalized = (field: keyof Pick<EditorForm, "title" | "slug" | "excerpt" | "content" | "meta_title" | "meta_description" | "meta_keywords">, value: string) => {
    setForm((current) => {
      const next = {
        ...current,
        [field]: { ...current[field], [activeLocale]: value },
      };

      if (field === "title" && isNew && !isExtraLocale && !current.slug[activeLocale]) {
        next.slug = { ...next.slug, [activeLocale]: slugify(value) };
      }

      return next;
    });
  };

  const savePage = async (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setError(null);
    setSuccess(null);

    if (!LOCALES.some((locale) => form.title[locale]?.trim())) {
      setError("Completează titlul în cel puțin o limbă.");
      return;
    }
    const missing = form.extra_locales.find((locale) => !form.title[locale]?.trim());
    if (missing) {
      if (editorRef.current) updateLocalized("content", editorRef.current.getData());
      setActiveLocale(missing);
      setError(`Completează titlul în ${missing.toUpperCase()} sau șterge limba.`);
      return;
    }

    try {
      setIsSaving(true);
      // getData also commits edits made while CKEditor's source mode is open.
      const payload = { ...form, content: { ...form.content, [activeLocale]: editorRef.current?.getData() ?? form.content[activeLocale] ?? "" } };
      setForm(payload);
      if (isNew) {
        const response = await adminApi.createPage(payload);
        setSuccess("Pagina a fost creată.");
        navigate(`/cms/${response.page.id}`, { replace: true });
      } else if (pageId) {
        await adminApi.updatePage(Number(pageId), payload);
        setSuccess("Pagina a fost salvată.");
      }
    } catch (saveError) {
      setError(saveError instanceof Error ? saveError.message : "Nu am putut salva pagina.");
    } finally {
      setIsSaving(false);
    }
  };

  if (isLoading) {
    return <div className="rounded-lg border bg-white p-6 text-sm text-slate-500">Se încarcă pagina...</div>;
  }

  return (
    <form className="w-full space-y-6" onSubmit={savePage}>
      <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="page-header">
          <button type="button" onClick={() => navigate("/cms")} className="inline-flex items-center gap-2 text-sm text-slate-500 hover:text-slate-900">
            <ArrowLeftIcon className="h-4 w-4" />
            Înapoi la pagini
          </button>
          <h1 className="page-title">{isNew ? "Creează pagină" : "Editează pagina"}</h1>
        </div>

        <Button type="submit" disabled={isSaving}>
          <SaveIcon className="h-4 w-4" />
          {isSaving ? "Se salvează..." : "Salvează pagina"}
        </Button>
      </div>

      {error ? <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</div> : null}
      {success ? <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{success}</div> : null}

      <Tabs defaultValue="data" onValueChange={() => {
        if (editorRef.current) updateLocalized("content", editorRef.current.getData());
      }}>
        <TabsList>
          <TabsTrigger value="data">
            <DatabaseIcon className="mr-2 h-4 w-4" />
            DATA
          </TabsTrigger>
          <TabsTrigger value="seo">
            <SearchIcon className="mr-2 h-4 w-4" />
            SEO
          </TabsTrigger>
        </TabsList>

        <Card className="mt-4 rounded-lg">
          <CardContent className="space-y-6 p-6">
            <div>
              <Label>Selectează limba</Label>
              <LocaleSwitcher
                className="mt-2"
                active={activeLocale}
                onActiveChange={(locale) => {
                  if (editorRef.current) updateLocalized("content", editorRef.current.getData());
                  setActiveLocale(locale);
                }}
                extraLocales={form.extra_locales}
                options={extraOptions}
                max={maxExtra}
                onAdd={(locale) => setForm((current) => ({ ...current, extra_locales: withLocale(current.extra_locales, locale) }))}
                onRemove={(locale) => {
                  setForm((current) => {
                    const next = { ...current, extra_locales: current.extra_locales.filter((code) => code !== locale) };
                    EXTRA_FIELDS.forEach((field) => { next[field] = withoutLocale(current[field], locale); });
                    return next;
                  });
                  if (activeLocale === locale) setActiveLocale("ro");
                }}
              />
              {isExtraLocale ? (
                <p className="mt-2 text-xs text-slate-500">Limbă suplimentară doar pentru această pagină: URL-ul (slug) rămâne cel din RO/RU/EN.</p>
              ) : null}
            </div>

            <TabsContent value="data" className="mt-0 space-y-5">
              <div className="grid gap-4 md:grid-cols-[1fr_220px]">
                <div className="space-y-2">
                  <Label htmlFor="page-title">Titlu</Label>
                  <Input id="page-title" value={form.title[activeLocale] ?? ""} onChange={(event) => updateLocalized("title", event.target.value)} placeholder="Titlul paginii" />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="page-status">Status</Label>
                  <select
                    id="page-status"
                    value={form.status}
                    onChange={(event) => setForm((current) => ({ ...current, status: event.target.value as EditorForm["status"] }))}
                    className="h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                  >
                    <option value="published">Published</option>
                    <option value="unpublished">Unpublished</option>
                  </select>
                </div>
              </div>

              <div className="space-y-2">
                <Label htmlFor="page-slug">Slug</Label>
                <Input id="page-slug" disabled={isExtraLocale} value={isExtraLocale ? form.slug.ro ?? "" : form.slug[activeLocale] ?? ""} onChange={(event) => updateLocalized("slug", slugify(event.target.value))} placeholder="slug-pagina" />
                <p className="text-xs text-slate-500">URL public: /page/{form.slug[activeLocale] || "slug-pagina"}</p>
              </div>

              <div className="space-y-2">
                <Label htmlFor="page-excerpt">Descriere scurtă</Label>
                <Textarea id="page-excerpt" value={form.excerpt[activeLocale] ?? ""} onChange={(event) => updateLocalized("excerpt", event.target.value)} />
              </div>

              <div className="space-y-2">
                <Label>Conținut</Label>
                <div className="flex flex-wrap gap-2">
                  <Button type="button" variant="outline" disabled={(form.content[activeLocale] ?? "").includes("[[price-plans]]")} onClick={() => {
                    const content = editorRef.current?.getData() ?? form.content[activeLocale] ?? "";
                    if (!content.includes("[[price-plans]]")) updateLocalized("content", `${content}<p>[[price-plans]]</p>`);
                  }}>
                    Inserează tarife dinamice
                  </Button>
                  {!(form.content[activeLocale] ?? "").trim() && (
                    <Button type="button" variant="outline" onClick={() => updateLocalized("content", pricingTemplate(activeLocale))}>
                      Șablon politică de prețuri
                    </Button>
                  )}
                </div>
                <p className="text-xs text-slate-500">
                  Tarifele se actualizează automat din „Planuri de preț”. Culorile, spațierea și formatarea sigură se păstrează la salvare.
                </p>
                <details className="text-xs text-slate-500">
                  <summary className="cursor-pointer">Formatare avansată în sursa HTML</summary>
                  <p className="mt-2">Păstrează [[price-plans]] într-un paragraf separat. Pentru carduri și accente poți folosi clasele cms-cards, cms-card, cms-card-gold, cms-callout, cms-gold și cms-muted. Scripturile, blocurile &lt;style&gt; și poziționarea peste interfața site-ului sunt eliminate.</p>
                </details>
                <div className="cms-editor min-h-[520px] rounded-lg border bg-white">
                  <CKEditor
                    key={activeLocale}
                    editor={ClassicEditor}
                    config={editorConfig}
                    data={form.content[activeLocale] ?? ""}
                    onReady={(editor) => { editorRef.current = editor; }}
                    onAfterDestroy={() => { editorRef.current = null; }}
                    onChange={(_, editor) => updateLocalized("content", editor.getData())}
                  />
                </div>
              </div>
            </TabsContent>

            <TabsContent value="seo" className="mt-0 space-y-5">
              <div className="space-y-2">
                <Label htmlFor="meta-title">Meta title</Label>
                <Input id="meta-title" value={form.meta_title[activeLocale] ?? ""} onChange={(event) => updateLocalized("meta_title", event.target.value)} />
              </div>
              <div className="space-y-2">
                <Label htmlFor="meta-description">Meta description</Label>
                <Textarea id="meta-description" value={form.meta_description[activeLocale] ?? ""} onChange={(event) => updateLocalized("meta_description", event.target.value)} />
              </div>
              <div className="space-y-2">
                <Label htmlFor="meta-keywords">Meta keywords</Label>
                <Textarea id="meta-keywords" value={form.meta_keywords[activeLocale] ?? ""} onChange={(event) => updateLocalized("meta_keywords", event.target.value)} />
              </div>
              <div className="space-y-2">
                <Label htmlFor="canonical-url">Canonical URL</Label>
                <Input id="canonical-url" value={form.canonical_url ?? ""} onChange={(event) => setForm((current) => ({ ...current, canonical_url: event.target.value }))} placeholder="https://filmoteca.md/page/..." />
              </div>
            </TabsContent>
          </CardContent>
        </Card>
      </Tabs>
    </form>
  );
}

function pricingTemplate(locale: string): string {
  const text = locale === "en"
    ? ["No subscriptions. Pay only for what you want to watch.", "Buy now. Watch when you want.", "Choose your film and the viewing option that suits you.", "How are prices determined?", "Prices depend on licensing terms, content, quality and the viewing period."]
    : locale === "ru"
      ? ["Без подписки. Платите только за то, что хотите посмотреть.", "Покупайте сейчас. Смотрите, когда удобно.", "Выберите фильм и подходящий вариант просмотра.", "Как формируются цены?", "Цены зависят от условий лицензирования, контента, качества и периода просмотра."]
      : ["Fără abonamente. Plătești doar pentru ceea ce vrei să privești.", "Cumpără acum. Privește când vrei.", "Alege filmul și opțiunea de vizionare care ți se potrivesc.", "Cum sunt stabilite prețurile?", "Prețurile depind de condițiile de licențiere, conținut, calitate și perioada de vizionare."];

  return `<p style="font-size:22px;font-weight:bold">${text[0]}</p><div class="cms-callout"><p class="cms-gold"><strong>${text[1]}</strong></p><p>${text[2]}</p></div><p>[[price-plans]]</p><div class="cms-card"><h2>${text[3]}</h2><p>${text[4]}</p></div>`;
}
