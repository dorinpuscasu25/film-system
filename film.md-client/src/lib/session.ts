export const API_URL = import.meta.env.VITE_API_URL ?? "https://filmmd-api.veezify.com/api/v1";
const AUTH_TOKEN_STORAGE_KEY = "film_auth_token";

export interface SessionProfilePayload {
  id: string | number;
  name: string;
  avatar_label?: string | null;
  avatar_color?: string | null;
  is_kids?: boolean;
  is_default?: boolean;
  max_age_rating?: string | null;
  has_pin?: boolean;
  sort_order?: number;
  favorite_slugs?: string[];
}

export interface SessionUserPayload {
  id: string | number;
  name: string;
  email: string;
  payment_phone?: string | null;
  preferred_locale?: "en" | "ro" | "ru" | null;
  avatar_url?: string | null;
  admin_panel_access?: boolean;
  permission_codes?: string[];
  wallet?: {
    id: string | number;
    currency: string;
    balance_amount: number;
  } | null;
  billing_address?: StorefrontBillingAddressPayload | null;
  profiles?: SessionProfilePayload[];
}

export interface AuthResponsePayload {
  token: string;
  user: SessionUserPayload;
  redirect_app?: "admin" | "client";
}

export interface LoginChallengePayload {
  next_step: "email_code" | "change_password";
  two_factor_required: boolean;
  password_change_required: boolean;
  challenge_token: string;
  email: string;
  expires_at?: string | null;
  message: string;
}

export type LoginResultPayload = AuthResponsePayload | LoginChallengePayload;

export function isLoginChallenge(result: LoginResultPayload): result is LoginChallengePayload {
  return "challenge_token" in result && !("token" in result);
}

export interface RegistrationStartPayload {
  message: string;
  email: string;
  expires_at?: string | null;
}

export interface StorefrontTransactionPayload {
  id: string | number;
  type: string;
  amount: number;
  balance_after?: number | null;
  currency: string;
  description?: string | null;
  status?: "pending" | "redirect_created" | "processing" | "paid" | "failed" | "canceled" | "refunded" | null;
  meta?: Record<string, unknown>;
  processed_at?: string | null;
  created_at?: string | null;
}

export interface StorefrontLibraryItemPayload {
  id: string | number;
  content_id: string | number;
  content_slug: string;
  content_title: string;
  content_type: "movie" | "documentary" | "short" | "animation" | "series";
  poster_url?: string | null;
  backdrop_url?: string | null;
  offer_id?: string | number | null;
  offer_name?: string | null;
  access_type: "free" | "rental" | "lifetime";
  quality?: string | null;
  status: "active" | "expired" | "revoked";
  is_active: boolean;
  currency: string;
  price_amount: number;
  granted_at?: string | null;
  expires_at?: string | null;
  activation_deadline_at?: string | null;
  activated_at?: string | null;
  awaiting_activation?: boolean;
  rental_duration_seconds?: number | null;
}

export interface StorefrontAccountPayload {
  user: SessionUserPayload;
  wallet: {
    id: string | number;
    currency: string;
    balance_amount: number;
  };
  payment_phone?: string | null;
  billing_address?: StorefrontBillingAddressPayload | null;
  transactions: StorefrontTransactionPayload[];
  library: StorefrontLibraryItemPayload[];
  favorites_by_profile: Record<string, string[]>;
}

export type StorefrontAccessLocation = "moldova" | "outside_moldova";

export interface StorefrontPurchasePayload {
  message: string;
  already_owned: boolean;
  wallet: {
    id: string | number;
    currency: string;
    balance_amount: number;
  };
  transaction?: StorefrontTransactionPayload | null;
  library_item: StorefrontLibraryItemPayload;
}

export interface StorefrontTopUpPayload {
  id: string;
  amount: number;
  currency: string;
  status: "pending" | "redirect_created" | "processing" | "paid" | "failed" | "canceled" | "refunded";
  provider_status?: string | null;
  provider_order_id?: string | null;
  provider_checkout_id?: string | null;
  provider_rrn?: string | null;
  payment_url?: string | null;
  provider?: "pay_filmoteca" | "mia" | "cybersource" | string | null;
  payment_method?: StorefrontTopUpMethod | null;
  provider_reference?: string | null;
  /** Victoriabank card (CyberSource Unified Checkout), while the session can still be used. */
  card_session?: {
    /** Unified Checkout session (add_card / pay stages); null for token_3ds. */
    session_jwt: string | null;
    client_library: string | null;
    client_library_integrity: string | null;
    /**
     * add_card: the form saves the card (0.00, nothing charged); pay: the payment itself;
     * token_3ds: a saved card paid from the server with 3-D Secure (no form, no CVV).
     */
    stage?: "add_card" | "pay" | "token_3ds";
    /** token_3ds only: hidden device data collection, then the issuer's challenge if it asks for one. */
    token?:
      | { step: "device"; ddc_url: string | null; access_token: string | null }
      | { step: "challenge"; step_up_url: string | null; access_token: string | null }
      | null;
    flow?: "direct" | "add_card" | "saved_card";
    /** The saved card this payment uses (pay stage of add_card / saved_card). */
    saved_card?: StorefrontSavedCard | null;
  } | null;
  /** MIA only, while the QR can still be paid. */
  qr?: {
    image: string | null;
    text: string | null;
    expires_at: string | null;
  } | null;
  billing_address_id?: string | number | null;
  access_location?: StorefrontAccessLocation | null;
  credited_at?: string | null;
  created_at?: string | null;
  updated_at?: string | null;
  billing_address?: Omit<StorefrontBillingAddressPayload, "id" | "is_default" | "created_at" | "updated_at"> | null;
}

export type StorefrontTopUpMethod = "card" | "mia";

export interface StorefrontTopUpMethodsPayload {
  methods: Array<{ id: StorefrontTopUpMethod; enabled: boolean; provider?: string; requires_phone?: boolean }>;
  default: StorefrontTopUpMethod | null;
  /** Cards kept as Victoriabank / CyberSource tokens for later top-ups. */
  saved_cards_enabled?: boolean;
}

/** A card saved as a CyberSource token: only brand, last 4 digits and expiry ever reach us. */
export interface StorefrontSavedCard {
  id: string;
  brand: "visa" | "mastercard" | string | null;
  last4: string | null;
  expiration_month: string | null;
  expiration_year: string | null;
  expired: boolean;
  is_default: boolean;
  last_used_at: string | null;
  created_at: string | null;
}

export interface StorefrontTopUpResponsePayload {
  top_up: StorefrontTopUpPayload;
}

export interface StorefrontBillingAddressPayload {
  id?: string | number;
  full_name: string;
  country_code: string;
  administrative_area?: string | null;
  city: string;
  postal_code: string;
  address_line1: string;
  address_line2?: string | null;
  is_default?: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface PublicPlatformSettingsPayload {
  contact?: {
    operator_name?: string | null;
    email?: string | null;
    phone?: string | null;
    address?: string | null;
    working_hours?: string | null;
    description?: string | null;
  } | null;
  terms_page_url?: string | null;
  terms_page?: {
    id: number;
    title?: string | null;
    slug: string;
    url: string;
  } | null;
}

export interface StorefrontPremiereLockPayload {
  id: number;
  title: string;
  starts_at: string;
  ends_at?: string | null;
}

export interface StorefrontPlaybackPayload {
  content: {
    id: string | number;
    slug: string;
    title: string;
    type: "movie" | "documentary" | "short" | "animation" | "series";
    type_label?: string;
    poster_url?: string | null;
    backdrop_url?: string | null;
  };
  episode?: {
    id: string;
    season_number: number;
    episode_number: number;
    title?: string | null;
    description?: string | null;
    runtime_minutes?: number | null;
    thumbnail_url?: string | null;
    backdrop_url?: string | null;
    bunny_library_id?: string | null;
    bunny_video_id?: string | null;
  } | null;
  playback: {
    url: string;
    embed_url?: string | null;
    /**
     * Resolved HLS playlist. When present we play it in our own player, which
     * is what makes ad breaks and the subtitle/quality controls possible —
     * Bunny's iframe cannot be reached from the page.
     */
    hls_url?: string | null;
    quality?: string | null;
    content_format_id?: number | null;
    drm?: {
      policy?: string | null;
      servers?: Record<string, string>;
      headers?: Record<string, string>;
      clear_keys?: Record<string, string>;
    };
    offer_type?: "free" | "rental" | "lifetime" | null;
    expires_at?: string | null;
    is_lifetime: boolean;
    country_code?: string | null;
    session_token?: string | null;
  };
  subtitles?: Array<{
    id: number;
    locale: string;
    label: string;
    url: string;
    is_default: boolean;
  }>;
  continue_watching?: {
    position_seconds: number;
    duration_seconds: number;
    watch_time_seconds: number;
    last_watched_at?: string | null;
  } | null;
  premiere_event?: StorefrontPremiereLockPayload | null;
}

export interface StorefrontPlaybackSessionPayload {
  session: {
    id: number;
    token: string;
    status: string;
    started_at?: string | null;
  };
}

export interface ContinueWatchingItemPayload {
  content_id: string | number;
  content_slug: string;
  title?: string | null;
  poster_url?: string | null;
  position_seconds: number;
  duration_seconds: number;
  progress_percent: number;
  last_watched_at?: string | null;
}

export interface ContinueWatchingResponsePayload {
  items: ContinueWatchingItemPayload[];
}

export interface RecommendationItemPayload {
  id: string | number;
  slug: string;
  title: string;
  poster_url?: string | null;
  backdrop_url?: string | null;
  type: "movie" | "documentary" | "short" | "animation" | "series";
}

export interface RecommendationsResponsePayload {
  items: RecommendationItemPayload[];
}

export interface StorefrontReviewPayload {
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

export interface StorefrontReviewResponsePayload {
  review: StorefrontReviewPayload;
  summary: {
    count: number;
    average_rating: number;
  };
}

export interface RequestErrorWithPayload extends Error {
  status?: number;
  payload?: Record<string, unknown>;
}

export interface ProfileMutationPayload {
  profile?: SessionProfilePayload;
  profiles: SessionProfilePayload[];
}

export interface FavoriteMutationPayload {
  favorites_by_profile: Record<string, string[]>;
}

function buildUrl(path: string, query?: Record<string, string | number | undefined>) {
  const params = new URLSearchParams();

  Object.entries(query ?? {}).forEach(([key, value]) => {
    if (value !== undefined && value !== "") {
      params.set(key, String(value));
    }
  });

  return `${API_URL}${path}${params.toString() ? `?${params.toString()}` : ""}`;
}

async function parseErrorMessage(response: Response): Promise<string> {
  try {
    const payload = await response.json();

    if (typeof payload?.message === "string" && payload.message.trim() !== "") {
      return payload.message;
    }

    const errors = payload?.errors;
    if (errors && typeof errors === "object") {
      const firstError = Object.values(errors)[0];
      if (Array.isArray(firstError) && typeof firstError[0] === "string") {
        return firstError[0];
      }
    }
  } catch {
    // Ignore parsing failures and fall back to a generic message.
  }

  return "The request could not be completed.";
}

async function requestJson<T>(
  path: string,
  init: RequestInit = {},
  query?: Record<string, string | number | undefined>,
  requireAuth = false,
): Promise<T> {
  const headers = new Headers(init.headers);
  headers.set("Accept", "application/json");

  if (init.body && !headers.has("Content-Type")) {
    headers.set("Content-Type", "application/json");
  }

  if (requireAuth) {
    const token = readAuthToken();

    if (!token) {
      throw new Error("Please log in to continue.");
    }

    headers.set("Authorization", `Bearer ${token}`);
  }

  const response = await fetch(buildUrl(path, query), {
    ...init,
    headers,
  });

  if (!response.ok) {
    let payload: Record<string, unknown> | undefined;
    try {
      payload = await response.clone().json();
    } catch {
      payload = undefined;
    }

    const error = new Error(await parseErrorMessage(response)) as RequestErrorWithPayload;
    error.status = response.status;
    error.payload = payload;
    throw error;
  }

  if (response.status === 204) {
    return undefined as T;
  }

  return response.json() as Promise<T>;
}

export function readAuthToken() {
  return localStorage.getItem(AUTH_TOKEN_STORAGE_KEY);
}

export function writeAuthToken(token: string) {
  localStorage.setItem(AUTH_TOKEN_STORAGE_KEY, token);
}

export function clearAuthToken() {
  localStorage.removeItem(AUTH_TOKEN_STORAGE_KEY);
}

export async function loginWithPassword(email: string, password: string) {
  return requestJson<LoginResultPayload>("/auth/login", {
    method: "POST",
    body: JSON.stringify({
      email,
      password,
      app: "client",
    }),
  });
}

export async function verifyLoginCode(challengeToken: string, code: string) {
  return requestJson<LoginResultPayload>("/auth/login/verify", {
    method: "POST",
    body: JSON.stringify({ challenge_token: challengeToken, code }),
  });
}

export async function resendLoginCode(challengeToken: string) {
  return requestJson<LoginChallengePayload>("/auth/login/resend", {
    method: "POST",
    body: JSON.stringify({ challenge_token: challengeToken }),
  });
}

export async function changePasswordOnLogin(challengeToken: string, password: string) {
  return requestJson<AuthResponsePayload>("/auth/login/password", {
    method: "POST",
    body: JSON.stringify({ challenge_token: challengeToken, password, password_confirmation: password }),
  });
}

export async function fetchPublicPlatformSettings(locale?: string) {
  return requestJson<PublicPlatformSettingsPayload>("/public/settings", {}, { locale });
}

export interface DevicePairingLookupPayload {
  user_code: string;
  device_name?: string | null;
  expires_at?: string | null;
}

export async function lookupDevicePairing(userCode: string) {
  return requestJson<DevicePairingLookupPayload>(
    `/device/${encodeURIComponent(userCode)}`,
    {},
    undefined,
    true,
  );
}

export async function authorizeDevicePairing(userCode: string, action: "approve" | "deny" = "approve") {
  return requestJson<{ message: string }>(
    "/device/authorize",
    {
      method: "POST",
      body: JSON.stringify({ user_code: userCode, action }),
    },
    undefined,
    true,
  );
}

export async function registerWithPassword(payload: {
  name: string;
  email: string;
  password: string;
  preferredLocale?: "en" | "ro" | "ru";
}) {
  return requestJson<RegistrationStartPayload>("/auth/register", {
    method: "POST",
    body: JSON.stringify({
      name: payload.name,
      email: payload.email,
      password: payload.password,
      password_confirmation: payload.password,
      preferred_locale: payload.preferredLocale,
    }),
  });
}

export async function verifyRegistrationCode(email: string, code: string) {
  return requestJson<AuthResponsePayload>("/auth/register/verify", {
    method: "POST",
    body: JSON.stringify({
      email,
      code,
    }),
  });
}

export async function resendRegistrationCode(email: string) {
  return requestJson<RegistrationStartPayload>("/auth/register/resend", {
    method: "POST",
    body: JSON.stringify({
      email,
    }),
  });
}

export async function fetchCurrentUser() {
  return requestJson<{ user: SessionUserPayload }>("/auth/me", {}, undefined, true);
}

export async function logoutCurrentUser() {
  return requestJson<void>("/auth/logout", {
    method: "POST",
  }, undefined, true);
}

export async function updateAccountSettings(payload: {
  name: string;
  email: string;
  preferredLocale?: "en" | "ro" | "ru";
}) {
  return requestJson<{ user: SessionUserPayload }>("/settings/profile", {
    method: "PUT",
    body: JSON.stringify({
      name: payload.name,
      email: payload.email,
      preferred_locale: payload.preferredLocale,
    }),
  }, undefined, true);
}

export async function updateAccountPassword(payload: {
  currentPassword: string;
  password: string;
}) {
  return requestJson<{ message: string }>("/settings/password", {
    method: "PUT",
    body: JSON.stringify({
      current_password: payload.currentPassword,
      password: payload.password,
      password_confirmation: payload.password,
    }),
  }, undefined, true);
}

export async function requestPasswordReset(email: string) {
  return requestJson<{ message: string }>("/auth/forgot-password", {
    method: "POST",
    body: JSON.stringify({ email }),
  });
}

export async function confirmPasswordReset(payload: {
  email: string;
  code: string;
  password: string;
}) {
  return requestJson<{ message: string }>("/auth/reset-password", {
    method: "POST",
    body: JSON.stringify({
      email: payload.email,
      code: payload.code,
      password: payload.password,
      password_confirmation: payload.password,
    }),
  });
}

export async function deleteCurrentAccount(payload: {
  currentPassword: string;
  reason?: string | null;
}) {
  return requestJson<{
    message: string;
    deleted_at: string;
    forfeited_balance: number;
    currency: string;
  }>("/settings/account", {
    method: "DELETE",
    body: JSON.stringify({
      current_password: payload.currentPassword,
      reason: payload.reason ?? null,
    }),
  }, undefined, true);
}

export async function fetchStorefrontAccount(locale?: "en" | "ro" | "ru") {
  return requestJson<StorefrontAccountPayload>("/storefront/account", {}, {
    locale,
  }, true);
}

export async function purchaseStorefrontOffer(
  offerId: string,
  locale?: "en" | "ro" | "ru",
  options?: {
    accountProfileId?: string | number | null;
    accessLocation?: StorefrontAccessLocation | null;
  },
) {
  return requestJson<StorefrontPurchasePayload>(`/storefront/offers/${offerId}/purchase`, {
    method: "POST",
    body: JSON.stringify({
      account_profile_id: options?.accountProfileId ?? undefined,
      access_location: options?.accessLocation ?? undefined,
    }),
  }, {
    locale,
  }, true);
}

export async function fetchStorefrontTopUpMethods() {
  return requestJson<StorefrontTopUpMethodsPayload>("/storefront/wallet/top-up-methods", {}, undefined, true);
}

export async function submitStorefrontCardResult(topUpId: string, resultJwt: string) {
  return requestJson<StorefrontTopUpResponsePayload>(`/storefront/wallet/top-ups/${topUpId}/card-result`, {
    method: "POST",
    body: JSON.stringify({ result_jwt: resultJwt }),
  }, undefined, true);
}

/** What only the browser knows, for 3-D Secure of a saved-card payment. */
export interface CardBrowserInfo {
  language: string;
  color_depth: number;
  screen_height: number;
  screen_width: number;
  time_difference: number;
  java_enabled: boolean;
}

/** Downloads the payment receipt PDF of a paid top-up (it needs the login token, so not a plain link). */
export async function downloadStorefrontTopUpReceipt(topUpId: string) {
  const token = readAuthToken();
  if (!token) {
    throw new Error("Please log in to continue.");
  }

  const response = await fetch(buildUrl(`/storefront/wallet/top-ups/${topUpId}/receipt`), {
    headers: { Accept: "application/pdf", Authorization: `Bearer ${token}` },
  });
  if (!response.ok) {
    throw new Error(await parseErrorMessage(response));
  }

  const disposition = response.headers.get("Content-Disposition") ?? "";
  const fileName = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? "bon-plata.pdf";
  const url = URL.createObjectURL(await response.blob());
  const link = document.createElement("a");
  link.href = url;
  link.download = fileName;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 30_000);
}

export async function authorizeStorefrontSavedCard(topUpId: string, browser: CardBrowserInfo) {
  return requestJson<StorefrontTopUpResponsePayload>(`/storefront/wallet/top-ups/${topUpId}/card-authorize`, {
    method: "POST",
    body: JSON.stringify({ browser }),
  }, undefined, true);
}

export async function fetchStorefrontSavedCards() {
  return requestJson<{ cards: StorefrontSavedCard[] }>("/storefront/wallet/cards", {}, undefined, true);
}

export async function deleteStorefrontSavedCard(cardId: string) {
  return requestJson<{ cards: StorefrontSavedCard[] }>(`/storefront/wallet/cards/${cardId}`, {
    method: "DELETE",
  }, undefined, true);
}

export async function cancelStorefrontWalletTopUp(topUpId: string) {
  return requestJson<StorefrontTopUpResponsePayload>(`/storefront/wallet/top-ups/${topUpId}/cancel`, {
    method: "POST",
  }, undefined, true);
}

export async function createStorefrontWalletTopUp(payload: {
  method?: StorefrontTopUpMethod;
  amount: number;
  currency: string;
  account_profile_id?: string | number | null;
  phone?: string;
  billing_address: StorefrontBillingAddressPayload;
  locale?: "en" | "ro" | "ru";
  /** Place of supply (art. 111 Cod fiscal), declared before paying. */
  access_location?: StorefrontAccessLocation | null;
  /** Pay with a saved card (CyberSource token). */
  saved_card_id?: string | null;
  /** Keep the new card for later top-ups (0.00 verification first, then the payment). */
  save_card?: boolean;
}) {
  return requestJson<StorefrontTopUpResponsePayload>("/storefront/wallet/top-ups", {
    method: "POST",
    body: JSON.stringify(payload),
  }, undefined, true);
}

export async function updateStorefrontBillingAddress(payload: StorefrontBillingAddressPayload) {
  return requestJson<{ billing_address: StorefrontBillingAddressPayload }>("/storefront/billing-address", {
    method: "PUT",
    body: JSON.stringify(payload),
  }, undefined, true);
}

interface TopUpLookupOptions {
  orderId?: string | null;
  checkoutId?: string | null;
  checkoutStatus?: string | null;
  rrn?: string | null;
}

function topUpLookupQuery(options?: TopUpLookupOptions) {
  return {
    order_id: options?.orderId ?? undefined,
    checkout_id: options?.checkoutId ?? undefined,
    checkout_status: options?.checkoutStatus ?? undefined,
    rrn: options?.rrn ?? undefined,
  };
}

export async function fetchStorefrontWalletTopUp(topUpId: string, options?: TopUpLookupOptions) {
  return requestJson<StorefrontTopUpResponsePayload>(
    `/storefront/wallet/top-ups/${topUpId}`,
    {},
    topUpLookupQuery(options),
    true,
  );
}

export async function fetchLatestStorefrontWalletTopUp(options?: TopUpLookupOptions) {
  return requestJson<StorefrontTopUpResponsePayload>(
    "/storefront/wallet/top-ups/latest",
    {},
    topUpLookupQuery(options),
    true,
  );
}

export async function fetchStorefrontPlayback(
  identifier: string,
  options?: {
    locale?: "en" | "ro" | "ru";
    episodeId?: string;
    accountProfileId?: string | number | null;
  },
) {
  return requestJson<StorefrontPlaybackPayload>(`/storefront/content/${identifier}/playback`, {}, {
    locale: options?.locale,
    episode_id: options?.episodeId,
    account_profile_id: options?.accountProfileId ?? undefined,
  }, true);
}

export async function startStorefrontPlaybackSession(
  identifier: string,
  payload: {
    content_format_id?: number | null;
    offer_id?: number | null;
    account_profile_id?: string | number | null;
    country_code?: string | null;
    device_type?: string | null;
  },
) {
  return requestJson<StorefrontPlaybackSessionPayload>(`/storefront/content/${identifier}/playback/session`, {
    method: "POST",
    body: JSON.stringify(payload),
  }, undefined, true);
}

export async function updateStorefrontWatchProgress(payload: {
  session_token: string;
  content_id: string | number;
  content_format_id?: number | null;
  episode_id?: string | null;
  position_seconds?: number;
  duration_seconds?: number;
  watch_time_seconds?: number;
  event_type: string;
  country_code?: string | null;
}) {
  return requestJson<{ session: { id: number; status: string; watch_time_seconds: number; max_position_seconds: number; expires_at?: string | null } }>(
    "/storefront/tracking/watch-progress",
    {
      method: "POST",
      body: JSON.stringify(payload),
    },
    undefined,
    true,
  );
}

export async function fetchContinueWatching(
  locale?: "en" | "ro" | "ru",
  accountProfileId?: string | number | null,
) {
  return requestJson<ContinueWatchingResponsePayload>("/storefront/continue-watching", {}, {
    locale,
    account_profile_id: accountProfileId ?? undefined,
  }, true);
}

export async function fetchStorefrontRecommendations(
  identifier: string,
  locale?: "en" | "ro" | "ru",
) {
  return requestJson<RecommendationsResponsePayload>(`/storefront/content/${identifier}/recommendations`, {}, {
    locale,
  }, true);
}

export async function submitStorefrontReview(
  identifier: string,
  payload: {
    rating: number;
    comment: string;
    locale?: "en" | "ro" | "ru";
    accountProfileId?: string | number | null;
  },
) {
  return requestJson<StorefrontReviewResponsePayload>(`/storefront/content/${identifier}/reviews`, {
    method: "POST",
    body: JSON.stringify({
      rating: payload.rating,
      comment: payload.comment,
      locale: payload.locale,
      account_profile_id: payload.accountProfileId,
    }),
  }, undefined, true);
}

export async function deleteStorefrontReview(identifier: string, reviewId: string) {
  return requestJson<{
    message: string;
    summary: { count: number; average_rating: number };
  }>(`/storefront/content/${identifier}/reviews/${reviewId}`, {
    method: "DELETE",
  }, undefined, true);
}

export async function createStorefrontProfile(payload: {
  name: string;
  avatarColor?: string;
  avatarLabel?: string;
  isKids?: boolean;
  /** The parental PIN, when the account has one and the new profile is not a kids one. */
  pin?: string;
}) {
  return requestJson<ProfileMutationPayload>("/storefront/profiles", {
    method: "POST",
    body: JSON.stringify({
      name: payload.name,
      avatar_color: payload.avatarColor,
      avatar_label: payload.avatarLabel,
      is_kids: payload.isKids,
      pin: payload.pin,
    }),
  }, undefined, true);
}

export async function updateStorefrontProfile(
  profileId: string,
  payload: {
    name: string;
    avatarColor?: string;
    avatarLabel?: string;
    isKids?: boolean;
    pin?: string;
  },
) {
  return requestJson<ProfileMutationPayload>(`/storefront/profiles/${profileId}`, {
    method: "PATCH",
    body: JSON.stringify({
      name: payload.name,
      avatar_color: payload.avatarColor,
      avatar_label: payload.avatarLabel,
      is_kids: payload.isKids,
      pin: payload.pin,
    }),
  }, undefined, true);
}

export async function deleteStorefrontProfile(profileId: string, pin?: string) {
  return requestJson<ProfileMutationPayload>(`/storefront/profiles/${profileId}`, {
    method: "DELETE",
    body: pin ? JSON.stringify({ pin }) : undefined,
  }, undefined, true);
}

/** True when the API refused because the parental PIN is needed (403 with `requires_pin`). */
export function isPinRequiredError(error: unknown): boolean {
  const requestError = error as RequestErrorWithPayload | null;
  return Boolean(requestError && requestError.status === 403 && requestError.payload?.requires_pin === true);
}

/** The profile whose PIN the API asked for, from a `requires_pin` refusal. */
export function pinRequiredProfileId(error: unknown): string | null {
  const profileId = (error as RequestErrorWithPayload | null)?.payload?.profile_id;
  return profileId === undefined || profileId === null ? null : String(profileId);
}

/** Sets or changes a profile's PIN. Changing an existing one takes the old PIN or the account password. */
export async function setStorefrontProfilePin(
  profileId: string,
  payload: { pin: string; maxAgeRating?: string | null; currentPin?: string; currentPassword?: string },
) {
  return requestJson<{ has_pin: boolean; max_age_rating: string | null }>(`/storefront/profiles/${profileId}/parental/pin`, {
    method: "POST",
    body: JSON.stringify({
      pin: payload.pin,
      max_age_rating: payload.maxAgeRating ?? null,
      current_pin: payload.currentPin || undefined,
      current_password: payload.currentPassword || undefined,
    }),
  }, undefined, true);
}

/** Removes a profile's PIN, with that PIN or, when it was forgotten, the account password. */
export async function clearStorefrontProfilePin(profileId: string, proof: { pin?: string; currentPassword?: string }) {
  return requestJson<{ has_pin: boolean }>(`/storefront/profiles/${profileId}/parental/pin`, {
    method: "DELETE",
    body: JSON.stringify({ pin: proof.pin || undefined, current_password: proof.currentPassword || undefined }),
  }, undefined, true);
}

/** Checks the PIN; the server then lets this profile past its age limit for 30 minutes. */
export async function unlockStorefrontProfile(profileId: string, pin: string) {
  return requestJson<{ unlocked: boolean; unlocked_for_seconds: number }>(`/storefront/profiles/${profileId}/parental/unlock`, {
    method: "POST",
    body: JSON.stringify({ pin }),
  }, undefined, true);
}

export type ReviewReportReason = "offensive" | "spam" | "spoiler" | "other";

/** Sends a review to moderation; it is hidden for the reporter right away. */
export async function reportStorefrontReview(identifier: string, reviewId: string, reason: ReviewReportReason) {
  return requestJson<{ message?: string; hidden?: boolean }>(`/storefront/content/${identifier}/reviews/${reviewId}/report`, {
    method: "POST",
    body: JSON.stringify({ reason }),
  }, undefined, true);
}

/** Hides every review of that person for the viewer, on the web and in the app. */
export async function blockStorefrontUser(userId: string) {
  return requestJson<{ message: string }>(`/storefront/users/${userId}/block`, { method: "POST" }, undefined, true);
}

export async function unblockStorefrontUser(userId: string) {
  return requestJson<{ message: string }>(`/storefront/users/${userId}/block`, { method: "DELETE" }, undefined, true);
}

export interface BlockedUserPayload {
  id: string;
  name: string;
  blocked_at?: string | null;
}

export async function fetchBlockedUsers() {
  return requestJson<{ items: BlockedUserPayload[] }>("/storefront/users/blocked", {}, undefined, true);
}

export async function favoriteStorefrontContent(profileId: string, identifier: string) {
  return requestJson<FavoriteMutationPayload>(`/storefront/profiles/${profileId}/favorites/${identifier}`, {
    method: "PUT",
  }, undefined, true);
}

export async function unfavoriteStorefrontContent(profileId: string, identifier: string) {
  return requestJson<FavoriteMutationPayload>(`/storefront/profiles/${profileId}/favorites/${identifier}`, {
    method: "DELETE",
  }, undefined, true);
}
