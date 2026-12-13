export interface CastMember {
  id: string;
  name: string;
  role: string;
  avatarUrl: string;
}

export interface CrewMember {
  id: string;
  name: string;
  job: string;
  avatarUrl: string;
}

export interface VideoAsset {
  id: string;
  type: 'trailer' | 'teaser' | 'clip' | 'extra' | 'behind_scenes' | 'interview';
  title: string;
  videoUrl: string;
  thumbnailUrl?: string;
  durationSeconds?: number;
  isPrimary?: boolean;
}

export interface Episode {
  id: string;
  episodeNumber: number;
  title: string;
  description?: string;
  runtimeMinutes?: number;
  thumbnailUrl?: string;
  backdropUrl?: string;
  bunnyLibraryId?: string;
  bunnyVideoId?: string;
  videoUrl?: string;
  trailerUrl?: string;
}

export interface Season {
  id: string;
  seasonNumber: number;
  title?: string;
  description?: string;
  posterUrl?: string;
  episodes: Episode[];
}

export interface Offer {
  id: string;
  name: string;
  accessType: 'free' | 'rental' | 'lifetime';
  quality: string;
  price: number;
  currency: string;
  rentalDays?: number;
  /** Set instead of rentalDays for a rental sold by the hour. */
  rentalHours?: number;
  playbackUrl?: string;
  /** Set when the price comes from a price plan: its public name and colour. */
  plan?: { name: string; color: string | null } | null;
}

export interface PremiereEventSummary {
  id: string;
  title: string;
  startsAt: string;
  endsAt?: string;
}

/** A title's texts in a language beyond the site's ro/ru/en (e.g. "de"); missing fields are null. */
export interface MovieExtraTranslation {
  locale: string;
  label: string;
  title: string | null;
  tagline: string | null;
  shortDescription: string | null;
  description: string | null;
}

export interface Movie {
  id: string;
  title: string;
  originalTitle: string;
  year: number;
  genres: string[];
  /** Genres with their slugs, to open the catalog filtered on one. */
  genreLinks?: Array<{ slug: string; label: string }>;
  country: string;
  countryCodes?: string[];
  rating: number;
  platformRating: number;
  runtimeMinutes?: number;
  ageRating?: string;
  ageRatingLabel?: string;
  audioLocales?: string[];
  subtitleLocales?: string[];
  price: number;
  accessDuration: number;
  posterUrl: string;
  backdropUrl: string;
  heroDesktopUrl?: string;
  heroMobileUrl?: string;
  previewImages?: string[];
  shortDescription?: string;
  tagline?: string;
  description: string;
  /** Extra languages the description can be read in (detail page only). */
  extraTranslations?: MovieExtraTranslation[];
  cast: CastMember[];
  crew?: CrewMember[];
  videos?: VideoAsset[];
  trailerUrl: string;
  metaTitle?: string;
  metaDescription?: string;
  canonicalUrl?: string;
  isNew: boolean;
  /** Badges set on the title in the admin taxonomy (Hit, Exclusiv, ...); the only ones shown. */
  badges?: MovieBadge[];
  isFree?: boolean;
  type: 'movie' | 'documentary' | 'short' | 'animation' | 'series';
  typeLabel?: string;
  seasons?: number;
  episodes?: number;
  seasonsData?: Season[];
  offers?: Offer[];
  premiereEvent?: PremiereEventSummary;
}

export interface UserProfile {
  id: string;
  name: string;
  avatarUrl: string;
  avatarLabel?: string;
  isKids: boolean;
  color: string;
  isDefault?: boolean;
  maxAgeRating?: string | null;
  /** Protected by a parental PIN: entering, changing or deleting it asks for the PIN. */
  hasPin?: boolean;
  favoriteSlugs?: string[];
}

export interface User {
  id: string;
  email: string;
  name: string;
  profiles: UserProfile[];
  activeProfileId?: string;
  preferredLocale?: string;
  adminPanelAccess?: boolean;
  permissionCodes?: string[];
}

export interface WalletTransaction {
  id: string;
  type: 'topup' | 'top_up' | 'purchase' | 'welcome_bonus' | 'refund' | 'adjustment';
  amount: number;
  balanceAfter?: number;
  currency?: string;
  description?: string;
  status?: 'pending' | 'redirect_created' | 'processing' | 'paid' | 'failed' | 'canceled' | 'refunded';
  date: string;
  movieTitle?: string;
  /** Where the money came from (top-ups and refunds): card, apple_pay, google_pay, mia, card_legacy. */
  channel?: string;
  cardBrand?: string;
  cardLast4?: string;
  fundingSource?: string;
  /** The card or MIA top-up behind this line: its receipt can be downloaded once paid. */
  paymentTopUpId?: string;
}

export interface Review {
  id: string;
  contentId?: string;
  userId: string;
  userName: string;
  userAvatar: string;
  rating: number;
  comment: string;
  date: string;
}

export interface Purchase {
  id: string;
  movieId: string;
  movieTitle: string;
  purchaseDate: string;
  expiresAt: string | null;
  activationDeadlineAt?: string | null;
  activatedAt?: string | null;
  price: number;
  currency?: string;
  quality?: string;
  accessType?: 'free' | 'rental' | 'lifetime';
  isActive?: boolean;
  posterUrl?: string;
  backdropUrl?: string;
  contentType?: 'movie' | 'documentary' | 'short' | 'animation' | 'series';
}

export interface Language {
  code: 'en' | 'ro' | 'ru';
  name: string;
  flag: string;
}

export interface MovieBadge {
  slug: string;
  label: string;
  color: string | null;
}
