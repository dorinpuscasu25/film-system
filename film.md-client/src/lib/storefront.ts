import { Movie, Offer } from "../types";

const API_URL = import.meta.env.VITE_API_URL ?? "https://filmmd-api.veezify.com/api/v1";
const DEFAULT_PAGE_SIZE = 24;
const FULL_CATALOG_PAGE_SIZE = 100;

type LocaleCode = "en" | "ro" | "ru";

export type StorefrontErrorCode =
  | "not_found"
  | "content_not_currently_available"
  | "playback_source_missing"
  | "territory_restricted";

export class StorefrontRequestError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly code: StorefrontErrorCode | null,
  ) {
    super(message);
    this.name = "StorefrontRequestError";
  }
}

interface PublicBadge {
  id: string;
  slug: string;
  label: string;
  color: string | null;
}

interface PublicOffer {
  id: string;
  name: string;
  offer_type: "free" | "rental" | "lifetime";
  quality: string;
  currency: string;
  price_amount: number;
  rental_days?: number | null;
  rental_hours?: number | null;
  plan?: { name: string; color: string | null } | null;
}

interface PublicCastMember {
  id: string;
  name: string;
  role: string;
  avatar_url?: string | null;
}

interface PublicCrewMember {
  id: string;
  name: string;
  job: string;
  avatar_url?: string | null;
}

interface PublicVideo {
  id: string;
  type: "trailer" | "teaser" | "clip" | "extra" | "behind_scenes" | "interview";
  title: string;
  description?: string | null;
  video_url: string;
  thumbnail_url?: string | null;
  duration_seconds?: number | null;
  is_primary?: boolean;
}

interface PublicEpisode {
  id: string;
  episode_number: number;
  title: string;
  description?: string | null;
  runtime_minutes?: number | null;
  thumbnail_url?: string | null;
  backdrop_url?: string | null;
  bunny_library_id?: string | null;
  bunny_video_id?: string | null;
  video_url?: string | null;
  trailer_url?: string | null;
}

interface PublicSeason {
  id: string;
  season_number: number;
  title?: string | null;
  description?: string | null;
  poster_url?: string | null;
  episodes: PublicEpisode[];
}

interface PublicContentCard {
  id: string;
  slug: string;
  type: "movie" | "documentary" | "short" | "animation" | "series";
  type_label?: string;
  title: string;
  original_title: string;
  short_description?: string;
  tagline?: string;
  release_year?: number | null;
  country_name?: string | null;
  country_code?: string | null;
  country_names?: string[] | null;
  country_codes?: string[] | null;
  imdb_rating?: number | null;
  platform_rating?: number | null;
  runtime_minutes?: number | null;
  age_rating?: string | null;
  age_rating_label?: string | null;
  audio_locales?: string[] | null;
  subtitle_locales?: string[] | null;
  genres: string[];
  genre_items?: Array<{ slug: string; label: string; color?: string | null }> | null;
  badges?: PublicBadge[];
  is_free?: boolean;
  poster_url: string;
  backdrop_url: string;
  hero_desktop_url?: string | null;
  hero_mobile_url?: string | null;
  trailer_url?: string | null;
  preview_images?: string[] | null;
  premiere_event?: {
    id: string | number;
    title: string;
    starts_at: string;
    ends_at?: string | null;
  } | null;
  lowest_price?: number;
  currency?: string;
  available_qualities?: string[];
}

interface PublicExtraTranslation {
  locale: string;
  label?: string | null;
  title?: string | null;
  tagline?: string | null;
  short_description?: string | null;
  description?: string | null;
}

interface PublicContentDetail extends PublicContentCard {
  description: string;
  extra_translations?: PublicExtraTranslation[] | null;
  meta_title?: string | null;
  meta_description?: string | null;
  canonical_url?: string | null;
  preview_images?: string[] | null;
  cast: PublicCastMember[];
  crew: PublicCrewMember[];
  videos: PublicVideo[];
  seasons: PublicSeason[];
  seasons_count?: number;
  episodes_count?: number;
  offers: PublicOffer[];
}

export interface PublicReview {
  id: string | number;
  content_id: string | number;
  user_id: string | number;
  user_name: string;
  user_avatar: string;
  rating: number;
  comment: string;
  status: "published" | "hidden";
  created_at: string;
  updated_at?: string | null;
}

export interface PublicReviewsResponse {
  items: PublicReview[];
  summary: {
    count: number;
    average_rating: number;
  };
}

interface HomeResponse {
  hero: PublicContentCard | null;
  hero_slides?: Array<{
    id: string;
    desktop_image_url: string;
    mobile_image_url?: string | null;
    eyebrow?: string | null;
    title: string;
    description?: string | null;
    primary_cta_label?: string | null;
    secondary_cta_label?: string | null;
    content: PublicContentCard;
  }>;
  sections?: Array<{
    id: string;
    name: string;
    section_type: "content_carousel";
    source_mode?: "manual" | "dynamic" | null;
    sort_order: number;
    title: string;
    subtitle?: string | null;
    items: PublicContentCard[];
  }>;
  free_to_watch: PublicContentCard[];
  latest: PublicContentCard[];
  movies: PublicContentCard[];
  series: PublicContentCard[];
}

export interface HomeHeroSlide {
  id: string;
  desktopImageUrl: string;
  mobileImageUrl?: string;
  eyebrow?: string;
  title: string;
  description?: string;
  primaryCtaLabel?: string;
  secondaryCtaLabel?: string;
  content: Movie;
}

export interface HomeCarouselSection {
  id: string;
  name: string;
  title: string;
  subtitle?: string;
  sourceMode?: "manual" | "dynamic";
  items: Movie[];
}

interface CatalogResponse {
  items: PublicContentCard[];
  page: number;
  page_size: number;
  total: number;
  filters?: {
    genres?: Array<{ value: string; label: string; count: number }>;
    years?: Array<{ value: string; label: string; count: number }>;
    countries?: Array<{ value: string; label: string; count: number }>;
    types?: Array<{ value: string; label: string; count: number }>;
    access?: Array<{ value: string; label: string; count: number }>;
  };
  taxonomy?: CatalogTaxonomyFilter | null;
  search_engine?: "meilisearch" | "database";
}

/** The collection / tag / badge the catalog is filtered by (from a menu link), with its name. */
export interface CatalogTaxonomyFilter {
  type: "collection" | "tag" | "badge";
  slug: string;
  label: string;
}

export interface PublicCmsPage {
  id: number;
  title: string;
  slug: string;
  excerpt?: string | null;
  content: string;
  meta_title?: string | null;
  meta_description?: string | null;
  meta_keywords?: string | null;
  canonical_url?: string | null;
  updated_at?: string | null;
}

export interface PublicMenuItem {
  id: number;
  menu_id: number;
  parent_id: number | null;
  /** Taken from what the item links to (page, film, content type, genre/collection/tag/badge). */
  label: string;
  /** "custom" only on older rows. */
  type: "page" | "content" | "content_type" | "taxonomy" | "custom";
  resolved_url: string;
  target: "_self" | "_blank";
  active: boolean;
  nestable: boolean;
  sort_order: number;
  depth: number;
}

export interface PublicMenuSummary {
  id: number;
  name: string;
  slug: string;
  location: string;
}

export interface PublicMenuResponse {
  menu: PublicMenuSummary | null;
  menus?: PublicMenuSummary[];
  items: PublicMenuItem[];
}

export interface HomeSections {
  hero: Movie | null;
  heroSlides: HomeHeroSlide[];
  sections: HomeCarouselSection[];
  freeToWatch: Movie[];
  latest: Movie[];
  movies: Movie[];
  series: Movie[];
}

export interface CatalogQuery {
  query?: string;
  type?: "movie" | "documentary" | "short" | "animation" | "series";
  genre?: string;
  /** Exact collection / tag / badge slug (menu items link to these). */
  collection?: string;
  tag?: string;
  badge?: string;
  access?: "free" | "paid";
  year?: string;
  country?: string;
  minRating?: number;
  sort?: "default" | "rating" | "newest";
  page?: number;
  pageSize?: number;
}

export interface CatalogFilterOption {
  value: string;
  label: string;
  count: number;
}

export interface CatalogFilters {
  genres: CatalogFilterOption[];
  years: CatalogFilterOption[];
  countries: CatalogFilterOption[];
  types: CatalogFilterOption[];
  access: CatalogFilterOption[];
}

export interface CatalogPageResult {
  items: Movie[];
  page: number;
  pageSize: number;
  total: number;
  filters: CatalogFilters;
  taxonomy: CatalogTaxonomyFilter | null;
  searchEngine: "meilisearch" | "database";
}

function arrayOf<T>(value: T[] | Record<string, T> | null | undefined): T[] {
  if (Array.isArray(value)) {
    return value;
  }

  if (value && typeof value === "object") {
    return Object.values(value);
  }

  return [];
}

function isDisplayString(value: string): boolean {
  const normalized = value.trim();

  return normalized.length > 0
    && !/Illuminate\\Support\\Collection/i.test(normalized)
    && !/^\[object\s+Object\]$/i.test(normalized)
    && !/^collection$/i.test(normalized);
}

function compactStrings(value: string[] | Record<string, string> | null | undefined): string[] {
  return arrayOf(value)
    .filter((item): item is string => typeof item === "string" && isDisplayString(item))
    .map((item) => item.trim());
}

async function fetchJson<T>(
  path: string,
  query?: Record<string, string | number | undefined>,
  init: RequestInit = {},
): Promise<T> {
  const params = new URLSearchParams();

  Object.entries(query ?? {}).forEach(([key, value]) => {
    if (value !== undefined && value !== "") {
      params.set(key, String(value));
    }
  });

  const url = `${API_URL}${path}${params.toString() ? `?${params.toString()}` : ""}`;
  const headers = new Headers(init.headers);
  headers.set("Accept", "application/json");

  const response = await fetch(url, {
    ...init,
    headers,
  });

  if (!response.ok) {
    const payload = await response.json().catch(() => null) as {
      code?: StorefrontErrorCode;
      message?: string;
    } | null;
    const code = payload?.code ?? (response.status === 404 ? "not_found" : null);

    throw new StorefrontRequestError(
      payload?.message ?? "Nu am putut încărca datele storefront.",
      response.status,
      code,
    );
  }

  return response.json() as Promise<T>;
}

function mapGenreLinks(value: PublicContentCard["genre_items"]): Array<{ slug: string; label: string }> {
  return arrayOf(value ?? [])
    .filter((genre) => genre && typeof genre.slug === "string" && genre.slug !== "" && typeof genre.label === "string" && isDisplayString(genre.label))
    .map((genre) => ({ slug: genre.slug, label: genre.label }));
}

function deriveAccessDuration(offers: Offer[], fallbackPrice: number) {
  const rentalOffer = offers.find((offer) => offer.accessType === "rental");
  if (rentalOffer?.rentalHours) {
    return rentalOffer.rentalHours;
  }
  if (rentalOffer?.rentalDays) {
    return rentalOffer.rentalDays * 24;
  }

  if (offers.some((offer) => offer.accessType === "free" || offer.accessType === "lifetime")) {
    return 999999;
  }

  return fallbackPrice === 0 ? 999999 : 48;
}

function mapOffer(offer: PublicOffer): Offer {
  return {
    id: offer.id,
    name: offer.name,
    accessType: offer.offer_type,
    quality: offer.quality,
    price: Number(offer.price_amount ?? 0),
    currency: offer.currency || "MDL",
    rentalDays: offer.rental_days ?? undefined,
    rentalHours: offer.rental_hours ?? undefined,
    plan: offer.plan?.name ? { name: offer.plan.name, color: offer.plan.color ?? null } : null,
  };
}

function mapCardToMovie(item: PublicContentCard): Movie {
  const availableQualities = compactStrings(item.available_qualities);
  const badges = arrayOf(item.badges);
  const countryNames = compactStrings(item.country_names);
  const countryCodes = compactStrings(item.country_codes);
  const offers = item.is_free
    ? [{
        id: `${item.slug}-free`,
        name: "Free access",
        accessType: "free" as const,
        quality: availableQualities[0] ?? "HD",
        price: 0,
        currency: item.currency || "MDL",
      }]
    : [];
  const currentYear = new Date().getFullYear();
  const year = item.release_year ?? currentYear;

  return {
    id: item.slug,
    title: item.title,
    originalTitle: item.original_title,
    year,
    genres: compactStrings(item.genres),
    genreLinks: mapGenreLinks(item.genre_items),
    country: countryNames.join(", ") || item.country_name || item.country_code || "Unknown",
    countryCodes: countryCodes.length > 0 ? countryCodes : (item.country_code ? [item.country_code] : []),
    rating: Number(item.imdb_rating ?? 0),
    platformRating: Number(item.platform_rating ?? 0),
    runtimeMinutes: item.runtime_minutes ?? undefined,
    ageRating: item.age_rating ?? undefined,
    ageRatingLabel: item.age_rating_label ?? undefined,
    audioLocales: compactStrings(item.audio_locales),
    subtitleLocales: compactStrings(item.subtitle_locales),
    price: Number(item.lowest_price ?? 0),
    accessDuration: deriveAccessDuration(offers, Number(item.lowest_price ?? 0)),
    posterUrl: item.poster_url,
    backdropUrl: item.backdrop_url,
    heroDesktopUrl: item.hero_desktop_url ?? undefined,
    heroMobileUrl: item.hero_mobile_url ?? undefined,
    previewImages: compactStrings(item.preview_images),
    shortDescription: item.short_description ?? "",
    tagline: item.tagline ?? "",
    description: item.short_description ?? item.tagline ?? "",
    cast: [],
    crew: [],
    videos: [],
    trailerUrl: item.trailer_url ?? "",
    premiereEvent: item.premiere_event
      ? {
          id: String(item.premiere_event.id),
          title: item.premiere_event.title,
          startsAt: item.premiere_event.starts_at,
          endsAt: item.premiere_event.ends_at ?? undefined,
        }
      : undefined,
    isNew: badges.some((badge) => badge.slug === "new") || year >= currentYear - 1,
    badges: badges
      .filter((badge) => badge?.label)
      .map((badge) => ({ slug: badge.slug, label: badge.label, color: badge.color ?? null })),
    isFree: Boolean(item.is_free),
    type: item.type,
    typeLabel: item.type_label,
    offers,
  };
}

function mapDetailToMovie(item: PublicContentDetail): Movie {
  const offers = arrayOf(item.offers).map(mapOffer);
  const badges = arrayOf(item.badges);
  const cast = arrayOf(item.cast);
  const crew = arrayOf(item.crew);
  const videos = arrayOf(item.videos);
  const seasons = arrayOf(item.seasons);
  const countryNames = compactStrings(item.country_names);
  const countryCodes = compactStrings(item.country_codes);
  const currentYear = new Date().getFullYear();
  const year = item.release_year ?? currentYear;

  return {
    id: item.slug,
    title: item.title,
    originalTitle: item.original_title,
    year,
    genres: compactStrings(item.genres),
    genreLinks: mapGenreLinks(item.genre_items),
    country: countryNames.join(", ") || item.country_name || item.country_code || "Unknown",
    countryCodes: countryCodes.length > 0 ? countryCodes : (item.country_code ? [item.country_code] : []),
    rating: Number(item.imdb_rating ?? 0),
    platformRating: Number(item.platform_rating ?? 0),
    runtimeMinutes: item.runtime_minutes ?? undefined,
    ageRating: item.age_rating ?? undefined,
    ageRatingLabel: item.age_rating_label ?? undefined,
    audioLocales: compactStrings(item.audio_locales),
    subtitleLocales: compactStrings(item.subtitle_locales),
    price: Number(item.lowest_price ?? 0),
    accessDuration: deriveAccessDuration(offers, Number(item.lowest_price ?? 0)),
    posterUrl: item.poster_url,
    backdropUrl: item.backdrop_url,
    heroDesktopUrl: item.hero_desktop_url ?? undefined,
    heroMobileUrl: item.hero_mobile_url ?? undefined,
    shortDescription: item.short_description ?? "",
    tagline: item.tagline ?? "",
    description: item.description ?? item.short_description ?? "",
    extraTranslations: arrayOf(item.extra_translations)
      .filter((translation) => typeof translation?.locale === "string" && translation.locale.trim() !== "")
      .map((translation) => ({
        locale: translation.locale,
        label: translation.label || translation.locale.toUpperCase(),
        title: translation.title || null,
        tagline: translation.tagline || null,
        shortDescription: translation.short_description || null,
        description: translation.description || null,
      })),
    cast: cast.map((member) => ({
      id: member.id,
      name: member.name,
      role: member.role,
      avatarUrl: member.avatar_url || item.poster_url,
    })),
    crew: crew.map((member) => ({
      id: member.id,
      name: member.name,
      job: member.job,
      avatarUrl: member.avatar_url || item.poster_url,
    })),
    videos: videos.map((video) => ({
      id: video.id,
      type: video.type,
      title: video.title,
      videoUrl: video.video_url,
      thumbnailUrl: video.thumbnail_url || item.backdrop_url,
      durationSeconds: video.duration_seconds ?? undefined,
      isPrimary: Boolean(video.is_primary),
    })),
    trailerUrl: item.trailer_url ?? videos.find((video) => video.is_primary)?.video_url ?? "",
    metaTitle: item.meta_title ?? undefined,
    metaDescription: item.meta_description ?? undefined,
    canonicalUrl: item.canonical_url ?? undefined,
    premiereEvent: item.premiere_event
      ? {
          id: String(item.premiere_event.id),
          title: item.premiere_event.title,
          startsAt: item.premiere_event.starts_at,
          endsAt: item.premiere_event.ends_at ?? undefined,
        }
      : undefined,
    isNew: badges.some((badge) => badge.slug === "new") || year >= currentYear - 1,
    badges: badges
      .filter((badge) => badge?.label)
      .map((badge) => ({ slug: badge.slug, label: badge.label, color: badge.color ?? null })),
    isFree: Boolean(item.is_free),
    type: item.type,
    typeLabel: item.type_label,
    seasons: item.seasons_count ?? seasons.length,
    episodes: item.episodes_count ?? seasons.reduce((sum, season) => sum + arrayOf(season.episodes).length, 0),
    seasonsData: [...seasons].sort((left, right) => left.season_number - right.season_number).map((season) => ({
      id: season.id,
      seasonNumber: season.season_number,
      title: season.title ?? undefined,
      description: season.description ?? undefined,
      posterUrl: season.poster_url ?? undefined,
      episodes: [...arrayOf(season.episodes)].sort((left, right) => left.episode_number - right.episode_number).map((episode) => ({
        id: episode.id,
        episodeNumber: episode.episode_number,
        title: episode.title,
        description: episode.description ?? undefined,
        runtimeMinutes: episode.runtime_minutes ?? undefined,
        thumbnailUrl: episode.thumbnail_url ?? undefined,
        backdropUrl: episode.backdrop_url ?? undefined,
        bunnyLibraryId: episode.bunny_library_id ?? undefined,
        bunnyVideoId: episode.bunny_video_id ?? undefined,
        videoUrl: episode.video_url ?? undefined,
        trailerUrl: episode.trailer_url ?? undefined,
      })),
    })),
    offers,
  };
}

export async function getHomeSections(locale: LocaleCode): Promise<HomeSections> {
  let cacheVersion: number | undefined;

  try {
    const versionResponse = await fetchJson<{ version: number }>("/public/home-version", undefined, {
      cache: "no-cache",
    });
    cacheVersion = Number.isFinite(versionResponse.version) ? versionResponse.version : undefined;
  } catch {
    cacheVersion = undefined;
  }

  const response = await fetchJson<HomeResponse>("/public/home", {
    locale,
    v: cacheVersion,
  });

  return {
    hero: response.hero ? mapCardToMovie(response.hero) : null,
    heroSlides: arrayOf(response.hero_slides).map((slide) => ({
      id: slide.id,
      desktopImageUrl: slide.desktop_image_url,
      mobileImageUrl: slide.mobile_image_url ?? undefined,
      eyebrow: slide.eyebrow ?? undefined,
      title: slide.title,
      description: slide.description ?? undefined,
      primaryCtaLabel: slide.primary_cta_label ?? undefined,
      secondaryCtaLabel: slide.secondary_cta_label ?? undefined,
      content: mapCardToMovie(slide.content),
    })),
    sections: arrayOf(response.sections).map((section) => ({
      id: section.id,
      name: section.name,
      title: section.title,
      subtitle: section.subtitle ?? undefined,
      sourceMode: section.source_mode ?? undefined,
      items: arrayOf(section.items).map(mapCardToMovie),
    })),
    freeToWatch: arrayOf(response.free_to_watch).map(mapCardToMovie),
    latest: arrayOf(response.latest).map(mapCardToMovie),
    movies: arrayOf(response.movies).map(mapCardToMovie),
    series: arrayOf(response.series).map(mapCardToMovie),
  };
}

export async function getCatalogPage(locale: LocaleCode, query: CatalogQuery = {}): Promise<CatalogPageResult> {
  const response = await fetchJson<CatalogResponse>("/public/catalog", {
    locale,
    query: query.query,
    type: query.type,
    genre: query.genre,
    collection: query.collection,
    tag: query.tag,
    badge: query.badge,
    access: query.access,
    year: query.year,
    country: query.country,
    min_rating: query.minRating,
    sort: query.sort,
    page: query.page ?? 1,
    page_size: query.pageSize ?? DEFAULT_PAGE_SIZE,
  });

  return {
    items: arrayOf(response.items).map(mapCardToMovie),
    page: response.page ?? 1,
    pageSize: response.page_size ?? DEFAULT_PAGE_SIZE,
    total: response.total ?? 0,
    filters: {
      genres: normalizeCatalogFilterOptions(response.filters?.genres),
      years: normalizeCatalogFilterOptions(response.filters?.years),
      countries: normalizeCatalogFilterOptions(response.filters?.countries),
      types: normalizeCatalogFilterOptions(response.filters?.types),
      access: normalizeCatalogFilterOptions(response.filters?.access),
    },
    taxonomy: response.taxonomy ?? null,
    searchEngine: response.search_engine ?? "database",
  };
}

function normalizeCatalogFilterOptions(value: unknown): CatalogFilterOption[] {
  if (
    value === null
    || typeof value !== "object"
    || Array.isArray(value) === false && "__PHP_Incomplete_Class_Name" in value
  ) {
    return [];
  }

  const items = Array.isArray(value) ? value : Object.values(value);

  return items.flatMap((item): CatalogFilterOption[] => {
    if (item === null || typeof item !== "object") {
      return [];
    }

    const record = item as Record<string, unknown>;
    const rawValue = record.value ?? record.code ?? record.slug ?? record.year ?? record.type;
    const optionValue = typeof rawValue === "string" || typeof rawValue === "number"
      ? String(rawValue).trim()
      : "";

    if (optionValue === "") {
      return [];
    }

    const rawLabel = record.label ?? record.name;
    const label = typeof rawLabel === "string" && rawLabel.trim() !== ""
      ? rawLabel.trim()
      : optionValue;
    const count = Number(record.count ?? 0);

    return [{
      value: optionValue,
      label,
      count: Number.isFinite(count) ? count : 0,
    }];
  });
}

export async function getFullCatalog(locale: LocaleCode, query: Omit<CatalogQuery, "page" | "pageSize"> = {}): Promise<Movie[]> {
  const items: Movie[] = [];
  let page = 1;
  let total = Number.POSITIVE_INFINITY;

  while (page <= Math.ceil(total / FULL_CATALOG_PAGE_SIZE)) {
    const response = await getCatalogPage(locale, {
      ...query,
      page,
      pageSize: FULL_CATALOG_PAGE_SIZE,
    });
    const pageItems = response.items ?? [];

    items.push(...pageItems);
    total = Number.isFinite(response.total) && response.total > 0 ? response.total : items.length;

    if (pageItems.length === 0 || page >= Math.ceil(total / FULL_CATALOG_PAGE_SIZE)) {
      break;
    }

    page += 1;
  }

  return items;
}

export async function getContentDetail(locale: LocaleCode, slug: string): Promise<Movie> {
  const response = await fetchJson<PublicContentDetail>(`/public/content/${slug}`, { locale });
  return mapDetailToMovie(response);
}

export async function fetchContentReviews(slug: string): Promise<PublicReviewsResponse> {
  // Signed in, the API leaves out the reviews of people the viewer blocked (here or in the app).
  const token = typeof window !== "undefined" ? window.localStorage.getItem("film_auth_token") : null;
  return fetchJson<PublicReviewsResponse>(`/public/content/${slug}/reviews`, undefined, token
    ? { headers: { Authorization: `Bearer ${token}` } }
    : {});
}

export async function getCmsPage(locale: LocaleCode, slug: string): Promise<PublicCmsPage> {
  return fetchJson<PublicCmsPage>(`/public/pages/${slug}`, { locale });
}

export async function getPublicMenu(locale: LocaleCode, location: "header" | "footer"): Promise<PublicMenuResponse> {
  return fetchJson<PublicMenuResponse>(`/public/menus/${location}`, { locale });
}
