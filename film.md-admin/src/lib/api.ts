import {
  AccountingFilters,
  AccountingTransactionsResponse,
  AdCampaignReport,
  AdminInvitation,
  AdminAdCampaign,
  AuditLogsResponse,
  AdminContent,
  AdminContentFilters,
  AdminContentOptions,
  AdminContentReview,
  AdminContentReviewsResponse,
  AdminUserContentOption,
  AdminOffer,
  AdminPermission,
  AdminRole,
  AdminTaxonomy,
  AdminUser,
  BulkDeleteUsersResult,
  AdCampaignPayload,
  AdCampaignsResponse,
  AnalyticsFilters,
  AnalyticsResponse,
  ContentFinancialsResponse,
  ContentPayload,
  FinancialSummaryResponse,
  CostSettingsPayload,
  CostSettingsResponse,
  DashboardResponse,
  ExportJobItem,
  ExportJobPayload,
  ExportJobsResponse,
  HomeCurationResponse,
  HomeCurationSection,
  OfferIndexResponse,
  OfferPayload,
  PricePlan,
  PricePlanApplyResult,
  PricePlanContent,
  PricePlanIndexResponse,
  PricePlanPayload,
  PricePlanPreview,
  PricePlanSaveResult,
  PaymentRefundPayload,
  PaymentRefundResponse,
  PaymentTopUpsResponse,
  PlaybackOpsResponse,
  RightsHolder,
  HolderAccessResult,
  TaxonomyIndexResponse,
  TaxonomyPayload,
  ManualRefundPayload,
  PaymentTopUpItem,
} from "../types";

const configuredApiUrl = import.meta.env.VITE_API_URL;
const API_URL =
  import.meta.env.DEV && configuredApiUrl?.startsWith("http://localhost:8000/api/")
    ? "/api/v1"
    : configuredApiUrl ?? "http://localhost:8000/api/v1";

let getAccessToken: (() => string | null) | null = null;

export function setAccessTokenGetter(getter: () => string | null) {
  getAccessToken = getter;
}

interface RequestOptions {
  data?: unknown;
  withAuth?: boolean;
  headers?: Record<string, string>;
}

export type LocaleMap = Record<string, string>;

export interface CmsPage {
  id: number;
  title: string;
  slug: string;
  status: "published" | "unpublished";
  status_label: string;
  published_at: string | null;
  updated_at: string | null;
  title_translations?: LocaleMap;
  slug_translations?: LocaleMap;
  excerpt_translations?: LocaleMap;
  content_translations?: LocaleMap;
  meta_title_translations?: LocaleMap;
  meta_description_translations?: LocaleMap;
  meta_keywords_translations?: LocaleMap;
  canonical_url?: string | null;
  extra_locales?: string[];
}

export interface CmsPagePayload {
  title: LocaleMap;
  slug: LocaleMap;
  status: "published" | "unpublished";
  excerpt: LocaleMap;
  content: LocaleMap;
  meta_title: LocaleMap;
  meta_description: LocaleMap;
  meta_keywords: LocaleMap;
  canonical_url?: string | null;
  /** The page's own extra languages (beyond ro/ru/en); the slug stays ro/ru/en. */
  extra_locales: string[];
}

/** What a menu item links to; "custom" only exists on older rows and can't be saved any more. */
export type MenuItemType = "page" | "content" | "content_type" | "taxonomy";

export interface MenuItem {
  id: number;
  menu_id: number;
  parent_id: number | null;
  /** Taken from what the item links to, in the admin's language. */
  label: string;
  type: MenuItemType | "custom";
  cms_page_id: number | null;
  content_id: number | null;
  taxonomy_id: number | null;
  taxonomy_type: string | null;
  content_type: string | null;
  resolved_url: string;
  target: "_self" | "_blank";
  active: boolean;
  public_visible: boolean;
  nestable: boolean;
  sort_order: number;
  depth: number;
}

export interface Menu {
  id: number;
  name: string;
  slug: string;
  location: "header" | "footer";
  location_label: string;
  description: string;
  active: boolean;
  items_count: number;
  updated_at: string | null;
  name_translations?: LocaleMap;
  description_translations?: LocaleMap;
  /** The menu's own extra languages (for its name and description). */
  extra_locales?: string[];
}

export interface MenuPayload {
  name: LocaleMap;
  slug?: string;
  location: "header" | "footer";
  description: LocaleMap;
  active: boolean;
  extra_locales: string[];
}

export interface MenuItemPayload {
  type: MenuItemType;
  cms_page_id?: number | null;
  content_id?: number | null;
  taxonomy_id?: number | null;
  content_type?: string | null;
  target: "_self" | "_blank";
  active: boolean;
  nestable: boolean;
  parent_id?: number | null;
  sort_order?: number;
}

export interface CmsOptions {
  locales: Array<{ value: string; label: string }>;
  extra_locale_options?: Array<{ value: string; label: string }>;
  max_extra_locales?: number;
  statuses?: Array<{ value: "published" | "unpublished"; label: string }>;
}

export interface MenuOptions extends CmsOptions {
  locations: Array<{ value: "header" | "footer"; label: string }>;
  pages: Array<{ id: number; title: string; slug: string; status: string }>;
  contents: Array<{ id: number; title: string; slug: string; status: string }>;
  item_types: Array<{ value: MenuItemType; label: string }>;
  content_types: Array<{ value: string; label: string }>;
  /** Genres, collections, tags and badges a menu item can link to. */
  taxonomies: Array<{ id: number; type: string; type_label: string; name: string; slug: string; active: boolean }>;
}

export type BackupComponent = "database" | "analytics" | "redis" | "media";
export type BackupRunStatus = "queued" | "running" | "completed" | "partial" | "failed";
export type BackupRemoteStatus = "skipped" | "pending" | "uploading" | "uploaded" | "failed" | "deleted";

export interface BackupArtifact {
  component: BackupComponent;
  label?: string;
  file: string | null;
  size?: number;
  sha256?: string | null;
  status: "completed" | "failed" | "skipped";
  verified?: boolean;
  error?: string | null;
  downloadable?: boolean;
  tables?: number;
  row_counts?: Record<string, { restored: number; live: number | null }>;
  meta?: {
    database?: string;
    format?: string;
    toc_entries?: number;
    server_version?: string | null;
    duration_seconds?: number;
    remote_path?: string;
    remote_bytes?: number;
    remote_objects?: number;
    encrypted?: boolean;
  };
}

export interface BackupRun {
  id: number;
  name: string;
  type: "backup" | "restore_test" | "restore";
  trigger: "manual" | "scheduled" | "cli" | "pre_restore";
  status: BackupRunStatus;
  components: BackupComponent[];
  artifacts: BackupArtifact[];
  size_bytes: number;
  encrypted: boolean;
  remote_status: BackupRemoteStatus;
  remote_path: string | null;
  remote_error: string | null;
  is_locked: boolean;
  note: string | null;
  error_message: string | null;
  has_files: boolean;
  files_deleted_at: string | null;
  requested_by: string | null;
  source_run: { id: number; name: string } | null;
  started_at: string | null;
  finished_at: string | null;
  duration_seconds: number | null;
  created_at: string | null;
  log: string | null;
}

export interface BackupSettings {
  enabled: boolean;
  schedule: string;
  timezone: string;
  components: Record<BackupComponent, boolean>;
  retention: { keep_last: number; keep_days: number };
  encryption: { enabled: boolean };
  remote: { enabled: boolean; destination: string; prune: boolean; rclone_config_set: boolean };
  notifications: { emails: string[]; on_failure: boolean; on_success: boolean; stale_after_hours: number };
}

export interface BackupSettingsPayload
  extends Partial<Omit<BackupSettings, "remote">> {
  remote?: Partial<Omit<BackupSettings["remote"], "rclone_config_set">> & {
    rclone_config?: string | null;
    clear_rclone_config?: boolean;
  };
}

export interface BackupToolStatus {
  available: boolean;
  version: string | null;
}

export interface BackupsResponse {
  overview: {
    last_success_at: string | null;
    last_run_status: BackupRunStatus | null;
    is_stale: boolean;
    next_run_at: string | null;
    stored_backups: number;
    stored_bytes: number;
    disk: { path: string; writable: boolean; free_bytes: number | null; total_bytes: number | null };
    active_run_id: number | null;
  };
  settings: BackupSettings;
  encryption_available: boolean;
  media_source: string | null;
  tools: {
    pg_dump: BackupToolStatus;
    pg_restore: BackupToolStatus;
    psql: BackupToolStatus;
    redis_cli: BackupToolStatus;
    rclone: BackupToolStatus;
    openssl: BackupToolStatus;
    postgres_server: { version: string | null; compatible: boolean };
  };
  pre_migration: Array<{ name: string; size: number; created_at: string }>;
  runs: BackupRun[];
  meta: { current_page: number; last_page: number; total: number };
}

export interface LoginChallenge {
  next_step: "email_code" | "change_password";
  two_factor_required: boolean;
  password_change_required: boolean;
  challenge_token: string;
  email: string;
  expires_at: string | null;
  message: string;
}

export interface LoginSession {
  token: string;
  user: AdminUser;
}

export type LoginResult = LoginSession | LoginChallenge;

export function isLoginChallenge(result: LoginResult): result is LoginChallenge {
  return "challenge_token" in result && !("token" in result);
}

export interface ApiRequestError extends Error {
  status?: number;
  errors?: Record<string, string[]>;
}

async function request<T>(
  method: "GET" | "POST" | "PATCH" | "PUT" | "DELETE",
  path: string,
  options: RequestOptions = {},
): Promise<T> {
  const { data, withAuth = true, headers = {} } = options;
  const requestHeaders = new Headers(headers);
  requestHeaders.set("Accept", "application/json");

  if (!(data instanceof FormData) && data !== undefined) {
    requestHeaders.set("Content-Type", "application/json");
  }

  if (withAuth && getAccessToken) {
    const token = getAccessToken();
    if (token) {
      requestHeaders.set("Authorization", `Bearer ${token}`);
    }
  }

  const response = await fetch(`${API_URL}${path}`, {
    method,
    headers: requestHeaders,
    body:
      data instanceof FormData
        ? data
        : data !== undefined
          ? JSON.stringify(data)
          : undefined,
  });

  if (!response.ok) {
    const payload = await response.json().catch(() => ({}));
    const error = new Error(payload.message ?? "Request failed.") as ApiRequestError;
    error.status = response.status;
    error.errors = payload.errors;
    throw error;
  }

  if (response.status === 204) {
    return undefined as T;
  }

  return response.json() as Promise<T>;
}

/** Mirrors UserController::BULK_DELETE_LIMIT in the API. */
export const BULK_DELETE_USERS_LIMIT = 100;

export const adminApi = {
  login(email: string, password: string) {
    return request<LoginResult>("POST", "/auth/login", {
      withAuth: false,
      data: { email, password, app: "admin" },
    });
  },

  verifyLoginCode(challengeToken: string, code: string) {
    return request<LoginResult>("POST", "/auth/login/verify", {
      withAuth: false,
      data: { challenge_token: challengeToken, code },
    });
  },

  resendLoginCode(challengeToken: string) {
    return request<LoginChallenge>("POST", "/auth/login/resend", {
      withAuth: false,
      data: { challenge_token: challengeToken },
    });
  },

  changePasswordOnLogin(challengeToken: string, password: string, passwordConfirmation: string) {
    return request<LoginSession>("POST", "/auth/login/password", {
      withAuth: false,
      data: { challenge_token: challengeToken, password, password_confirmation: passwordConfirmation },
    });
  },

  forgotPassword(email: string) {
    return request<{ message: string }>("POST", "/auth/forgot-password", {
      withAuth: false,
      data: { email },
    });
  },

  resetPassword(email: string, code: string, password: string, passwordConfirmation: string) {
    return request<{ message: string }>("POST", "/auth/reset-password", {
      withAuth: false,
      data: { email, code, password, password_confirmation: passwordConfirmation },
    });
  },

  showInvitation(token: string) {
    return request<{ invitation: AdminInvitation }>("GET", `/invites/${encodeURIComponent(token)}`, { withAuth: false });
  },

  acceptInvitation(token: string, payload: { name: string; password: string; password_confirmation: string }) {
    return request<LoginSession & { redirect_app: "admin" | "client" }>(
      "POST",
      `/invites/${encodeURIComponent(token)}/accept`,
      { withAuth: false, data: payload },
    );
  },

  me() {
    return request<{ user: AdminUser }>("GET", "/auth/me");
  },

  logout() {
    return request<void>("POST", "/auth/logout");
  },

  clearAllCaches() {
    return request<{
      message: string;
      application_cache: "cleared";
      cloudflare_cache: "purged" | "not_configured" | "failed";
      version: number;
    }>("DELETE", "/admin/cache");
  },

  getDashboard(range?: "7days" | "30days" | "3months") {
    const query = range ? `?range=${range}` : "";
    return request<DashboardResponse>("GET", `/admin/dashboard${query}`);
  },

  getAnalytics(filters: AnalyticsFilters = {}) {
    const searchParams = new URLSearchParams();

    Object.entries(filters).forEach(([key, value]) => {
      if (value !== undefined && value !== null && value !== "") {
        searchParams.set(key, String(value));
      }
    });

    const query = searchParams.toString();
    return request<AnalyticsResponse>("GET", `/admin/analytics${query ? `?${query}` : ""}`);
  },

  getAccountingTransactions(filters: AccountingFilters = {}) {
    const searchParams = new URLSearchParams();

    Object.entries(filters).forEach(([key, value]) => {
      if (value !== undefined && value !== null && value !== "") {
        searchParams.set(key, String(value));
      }
    });

    const query = searchParams.toString();
    return request<AccountingTransactionsResponse>(
      "GET",
      `/admin/accounting/transactions${query ? `?${query}` : ""}`,
    );
  },

  getRightsReporting<T = unknown>(filters: Record<string, string | number | undefined> = {}) {
    const searchParams = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => {
      if (value !== undefined && value !== "") searchParams.set(key, String(value));
    });
    const query = searchParams.toString();
    return request<T>("GET", `/admin/reporting${query ? `?${query}` : ""}`);
  },

  getFinanceReport(filters: { from: string; to: string; content_id?: number }) {
    const searchParams = new URLSearchParams({ from: filters.from, to: filters.to });
    if (filters.content_id) searchParams.set("content_id", String(filters.content_id));
    return request<FinanceReportResponse>("GET", `/admin/finance/report?${searchParams.toString()}`);
  },

  getReportingSettlements<T = unknown>(month: string) {
    return request<T>("GET", `/admin/reporting/settlements?month=${encodeURIComponent(month)}`);
  },
  closeReportingPeriod(month: string) {
    return request<{ period: { id: number; month: string; status: string; closed_at: string } }>("POST", `/admin/reporting/periods/${month}/close`);
  },
  createHolderPayout(payload: Record<string, unknown>) {
    return request<{ payout: { id: number } }>("POST", "/admin/reporting/payouts", { data: payload });
  },
  updateHolderPayout(id: number, payload: Record<string, unknown>) {
    return request<{ payout: { id: number } }>("PATCH", `/admin/reporting/payouts/${id}`, { data: payload });
  },
  deleteHolderPayout(id: number) {
    return request<void>("DELETE", `/admin/reporting/payouts/${id}`);
  },
  getAppleSettlements<T = unknown>() {
    return request<T>("GET", "/admin/reporting/apple-settlements");
  },
  importAppleSettlement(form: FormData) {
    return request<{ import: { id: number; matched_lots: number; revalued_sales: number; regularised_sales: number } }>("POST", "/admin/reporting/apple-settlements", { data: form });
  },
  getUnvalidatedSales<T = unknown>() {
    return request<T>("GET", "/admin/reporting/unvalidated");
  },
  getRightsReportingProfiles<T = unknown>() {
    return request<T>("GET", "/admin/reporting/profiles");
  },

  createRightsContract<T = unknown>(payload: Record<string, unknown>) {
    return request<T>("POST", "/admin/reporting/contracts", { data: payload });
  },

  createFiscalProfile<T = unknown>(payload: Record<string, unknown>) {
    return request<T>("POST", "/admin/reporting/fiscal-profiles", { data: payload });
  },

  createReportingSettings<T = unknown>(payload: Record<string, unknown>) {
    return request<T>("POST", "/admin/reporting/settings", { data: payload });
  },

  captureMissingReportingSales() {
    return request<{ captured: number; repaired: number; still_pending: number }>(
      "POST",
      "/admin/reporting/capture-missing",
    );
  },

  onboardReportingHolder<T = unknown>(payload: Record<string, unknown>) {
    return request<T>("POST", "/admin/reporting/holders", { data: payload });
  },

  getCostSettings() {
    return request<CostSettingsResponse>("GET", "/admin/cost-settings");
  },

  saveCostSettings(payload: CostSettingsPayload) {
    return request<{ version: unknown }>("POST", "/admin/cost-settings", {
      data: payload,
    });
  },

  getExports() {
    return request<ExportJobsResponse>("GET", "/admin/exports");
  },

  createExportJob(payload: ExportJobPayload) {
    return request<{ job: ExportJobItem }>("POST", "/admin/exports", {
      data: payload,
    });
  },

  getPaymentTopUps(search?: string) {
    const query = search?.trim() ? `?search=${encodeURIComponent(search.trim())}` : "";
    return request<PaymentTopUpsResponse>("GET", `/admin/payments/top-ups${query}`);
  },

  refundPaymentTopUp(topUpId: string, payload: PaymentRefundPayload) {
    return request<PaymentRefundResponse>("POST", `/admin/payments/top-ups/${topUpId}/refunds`, {
      data: payload,
    });
  },

  recordManualRefund(topUpId: string, payload: ManualRefundPayload) {
    return request<PaymentRefundResponse>("POST", `/admin/payments/top-ups/${topUpId}/manual-refunds`, {
      data: payload,
    });
  },

  returnPurchase(transactionId: number, reason: string) {
    return request<{ returned: boolean }>("POST", `/admin/wallet-transactions/${transactionId}/return`, {
      data: { reason },
    });
  },

  recheckPaymentTopUp(topUpId: string) {
    return request<{ top_up: PaymentTopUpItem }>("POST", `/admin/payments/top-ups/${topUpId}/recheck`);
  },

  async downloadExportJob(jobId: number, fallbackFileName?: string | null) {
    const headers = new Headers({
      Accept: "application/octet-stream",
    });

    if (getAccessToken) {
      const token = getAccessToken();
      if (token) {
        headers.set("Authorization", `Bearer ${token}`);
      }
    }

    const response = await fetch(`${API_URL}/admin/exports/${jobId}/download`, {
      method: "GET",
      headers,
    });

    if (!response.ok) {
      const payload = await response.json().catch(() => ({}));
      throw new Error(payload.message ?? "Export download failed.");
    }

    const blob = await response.blob();
    const contentDisposition = response.headers.get("Content-Disposition");
    const fileNameMatch = contentDisposition?.match(/filename="?([^"]+)"?/i);
    const fileName = fileNameMatch?.[1] ?? fallbackFileName ?? `export-${jobId}`;
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.URL.revokeObjectURL(url);
  },

  getPlaybackOps() {
    return request<PlaybackOpsResponse>("GET", "/admin/playback/sessions");
  },

  getAuditLogs(filters?: { action?: string; entity_type?: string; user_id?: number }) {
    const searchParams = new URLSearchParams();
    if (filters?.action) {
      searchParams.set("action", filters.action);
    }
    if (filters?.entity_type) {
      searchParams.set("entity_type", filters.entity_type);
    }
    if (filters?.user_id) {
      searchParams.set("user_id", String(filters.user_id));
    }

    const query = searchParams.toString();
    return request<AuditLogsResponse>("GET", `/admin/audit-logs${query ? `?${query}` : ""}`);
  },

  revokePlaybackSession(sessionId: number) {
    return request<void>("POST", `/admin/playback/sessions/${sessionId}/revoke`);
  },

  getAdCampaigns() {
    return request<AdCampaignsResponse>("GET", "/admin/ad-campaigns");
  },

  createAdCampaign(payload: AdCampaignPayload) {
    return request<{ campaign: AdminAdCampaign }>("POST", "/admin/ad-campaigns", {
      data: payload,
    });
  },

  updateAdCampaign(campaignId: number, payload: AdCampaignPayload) {
    return request<{ campaign: AdminAdCampaign }>("PATCH", `/admin/ad-campaigns/${campaignId}`, {
      data: payload,
    });
  },

  deleteAdCampaign(campaignId: number) {
    return request<void>("DELETE", `/admin/ad-campaigns/${campaignId}`);
  },

  getHomeCuration() {
    return request<HomeCurationResponse>("GET", "/admin/home-curation");
  },

  updateHomeCuration(payload: { sections: HomeCurationSection[] }) {
    return request<{ sections: HomeCurationSection[] }>("PUT", "/admin/home-curation", {
      data: payload,
    });
  },

  getContentIndex(search?: string) {
    const query = search?.trim();
    const path = query ? `/admin/content?search=${encodeURIComponent(query)}` : "/admin/content";

    return request<{ items: AdminContent[]; filters: AdminContentFilters }>("GET", path);
  },

  getPages() {
    return request<{ items: CmsPage[]; options: CmsOptions }>("GET", "/admin/pages");
  },

  getPage(pageId: number) {
    return request<{ page: CmsPage; options: CmsOptions }>("GET", `/admin/pages/${pageId}`);
  },

  createPage(payload: CmsPagePayload) {
    return request<{ page: CmsPage }>("POST", "/admin/pages", { data: payload });
  },

  updatePage(pageId: number, payload: CmsPagePayload) {
    return request<{ page: CmsPage }>("PATCH", `/admin/pages/${pageId}`, { data: payload });
  },

  cancelInvitation(invitationId: number) {
    return request<{ invitation: AdminInvitation }>("POST", `/admin/invitations/${invitationId}/cancel`);
  },

  /** Cancels up to BULK_DELETE_USERS_LIMIT invitations; accepted ones come back in `skipped`. */
  bulkCancelInvitations(ids: number[]) {
    return request<{
      cancelled_ids: number[];
      skipped: Array<{ id: number; email: string | null; reason: "accepted" | "not_found" }>;
      invitations: AdminInvitation[];
    }>("POST", "/admin/invitations/bulk-cancel", { data: { ids } });
  },

  deleteUser(userId: number, reason?: string) {
    return request<void>("DELETE", `/admin/users/${userId}`, { data: reason ? { reason } : {} });
  },

  /** Server accepts at most BULK_DELETE_USERS_LIMIT ids per request. */
  bulkDeleteUsers(ids: number[], reason?: string) {
    return request<BulkDeleteUsersResult>("POST", "/admin/users/bulk-delete", {
      data: reason ? { ids, reason } : { ids },
    });
  },

  deletePage(pageId: number) {
    return request<void>("DELETE", `/admin/pages/${pageId}`);
  },

  uploadCmsImage(file: File) {
    const formData = new FormData();
    formData.append("file", file);
    formData.append("directory", "cms");

    return request<{ url: string }>("POST", "/admin/pages/upload", { data: formData });
  },

  getMenus() {
    return request<{ items: Menu[]; options: MenuOptions }>("GET", "/admin/menus");
  },

  getMenu(menuId: number) {
    return request<{ menu: Menu; items: MenuItem[]; options: MenuOptions }>("GET", `/admin/menus/${menuId}`);
  },

  createMenu(payload: MenuPayload) {
    return request<{ menu: Menu }>("POST", "/admin/menus", { data: payload });
  },

  updateMenu(menuId: number, payload: MenuPayload) {
    return request<{ menu: Menu }>("PATCH", `/admin/menus/${menuId}`, { data: payload });
  },

  deleteMenu(menuId: number) {
    return request<void>("DELETE", `/admin/menus/${menuId}`);
  },

  createMenuItem(menuId: number, payload: MenuItemPayload) {
    return request<{ item: MenuItem }>("POST", `/admin/menus/${menuId}/items`, { data: payload });
  },

  updateMenuItem(menuId: number, itemId: number, payload: MenuItemPayload) {
    return request<{ item: MenuItem }>("PATCH", `/admin/menus/${menuId}/items/${itemId}`, { data: payload });
  },

  deleteMenuItem(menuId: number, itemId: number) {
    return request<void>("DELETE", `/admin/menus/${menuId}/items/${itemId}`);
  },

  reorderMenuItems(menuId: number, items: Array<{ id: number; parent_id: number | null; sort_order: number; depth: number }>) {
    return request<{ items: MenuItem[] }>("PUT", `/admin/menus/${menuId}/items/reorder`, { data: { items } });
  },

  getContentOptions() {
    return request<{ options: AdminContentOptions }>("GET", "/admin/content/options");
  },

  getContent(contentId: number) {
    return request<{ content: AdminContent; options: AdminContentOptions }>(
      "GET",
      `/admin/content/${contentId}`,
    );
  },

  createContent(payload: ContentPayload) {
    return request<{ content: AdminContent }>("POST", "/admin/content", {
      data: payload,
    });
  },

  updateContent(contentId: number, payload: ContentPayload) {
    return request<{ content: AdminContent }>("PATCH", `/admin/content/${contentId}`, {
      data: payload,
    });
  },

  deleteContent(contentId: number) {
    return request<void>("DELETE", `/admin/content/${contentId}`);
  },

  getContentFinancials(contentId: number, months = 12) {
    return request<ContentFinancialsResponse>(
      "GET",
      `/admin/content/${contentId}/financials?months=${months}`,
    );
  },

  getReviews(query?: { contentId?: number; status?: "published" | "hidden" }) {
    const params = new URLSearchParams();
    if (query?.contentId) {
      params.set("content_id", String(query.contentId));
    }
    if (query?.status) {
      params.set("status", query.status);
    }
    const suffix = params.toString() ? `?${params.toString()}` : "";
    return request<AdminContentReviewsResponse>("GET", `/admin/reviews${suffix}`);
  },

  getContentReviews(contentId: number) {
    return request<AdminContentReviewsResponse>("GET", `/admin/content/${contentId}/reviews`);
  },

  updateReview(reviewId: number, payload: { status: "published" | "hidden" }) {
    return request<{ review: AdminContentReview }>("PATCH", `/admin/reviews/${reviewId}`, {
      data: payload,
    });
  },

  deleteReview(reviewId: number) {
    return request<void>("DELETE", `/admin/reviews/${reviewId}`);
  },

  getFinancialSummary() {
    return request<FinancialSummaryResponse>("GET", "/admin/financial-summary");
  },

  uploadFile(file: File, directory?: string) {
    const formData = new FormData();
    formData.append("file", file);
    if (directory) {
      formData.append("directory", directory);
    }
    return request<{ url: string }>("POST", "/admin/upload", {
      data: formData,
    });
  },

  /** Uploads an ad creative. `kind=video` is what allows a non-image file. */
  uploadAdCreative(file: File) {
    const formData = new FormData();
    formData.append("file", file);
    formData.append("kind", "video");
    formData.append("directory", "media/spots");
    return request<{ url: string }>("POST", "/admin/upload", {
      data: formData,
    });
  },

  uploadFiles(files: File[], directory?: string) {
    const formData = new FormData();
    for (const file of files) {
      formData.append("files[]", file);
    }
    if (directory) {
      formData.append("directory", directory);
    }
    return request<{ urls: string[]; errors: Array<{ index: number; name: string; error: string }> }>(
      "POST",
      "/admin/upload",
      { data: formData },
    );
  },

  deleteUpload(url: string) {
    return request<void>("DELETE", "/admin/upload", {
      data: { url },
    });
  },

  getOffers() {
    return request<OfferIndexResponse>("GET", "/admin/offers");
  },

  createOffer(payload: OfferPayload) {
    return request<{ offer: AdminOffer }>("POST", "/admin/offers", {
      data: payload,
    });
  },

  updateOffer(offerId: number, payload: OfferPayload) {
    return request<{ offer: AdminOffer }>("PATCH", `/admin/offers/${offerId}`, {
      data: payload,
    });
  },

  deleteOffer(offerId: number) {
    return request<void>("DELETE", `/admin/offers/${offerId}`);
  },

  getPricePlans() {
    return request<PricePlanIndexResponse>("GET", "/admin/price-plans");
  },

  createPricePlan(payload: PricePlanPayload) {
    return request<{ plan: PricePlan }>("POST", "/admin/price-plans", { data: payload });
  },

  updatePricePlan(planId: number, payload: PricePlanPayload) {
    return request<{ plan: PricePlan; result: PricePlanSaveResult }>("PATCH", `/admin/price-plans/${planId}`, {
      data: payload,
    });
  },

  previewPricePlan(planId: number, payload: PricePlanPayload) {
    return request<PricePlanPreview>("POST", `/admin/price-plans/${planId}/preview`, { data: payload });
  },

  applyPricePlan(planId: number, contentIds: number[]) {
    return request<{ plan: PricePlan; results: PricePlanApplyResult[] }>("POST", `/admin/price-plans/${planId}/apply`, {
      data: { content_ids: contentIds },
    });
  },

  getPricePlanContents(planId: number) {
    return request<{ items: PricePlanContent[] }>("GET", `/admin/price-plans/${planId}/contents`);
  },

  detachPricePlan(planId: number, contentIds: number[]) {
    return request<{ plan: PricePlan; results: PricePlanApplyResult[] }>("POST", `/admin/price-plans/${planId}/detach`, {
      data: { content_ids: contentIds },
    });
  },

  setContentPricePlans(contentId: number, planIds: number[]) {
    return request<{ price_plan_ids: number[]; result: PricePlanApplyResult }>("PUT", `/admin/contents/${contentId}/price-plans`, {
      data: { price_plan_ids: planIds },
    });
  },

  deletePricePlan(planId: number) {
    return request<void>("DELETE", `/admin/price-plans/${planId}`);
  },

  getUsers() {
    return request<{ users: AdminUser[]; invitations: AdminInvitation[]; content_options: AdminUserContentOption[] }>(
      "GET",
      "/admin/users",
    );
  },

  getRoles() {
    return request<{ roles: AdminRole[]; permissions: AdminPermission[] }>(
      "GET",
      "/admin/roles",
    );
  },

  getTaxonomies() {
    return request<TaxonomyIndexResponse>("GET", "/admin/taxonomies");
  },

  createTaxonomy(payload: TaxonomyPayload) {
    return request<{ taxonomy: AdminTaxonomy }>("POST", "/admin/taxonomies", {
      data: payload,
    });
  },

  updateTaxonomy(taxonomyId: number, payload: TaxonomyPayload) {
    return request<{ taxonomy: AdminTaxonomy }>(
      "PATCH",
      `/admin/taxonomies/${taxonomyId}`,
      {
        data: payload,
      },
    );
  },

  deleteTaxonomy(taxonomyId: number) {
    return request<void>("DELETE", `/admin/taxonomies/${taxonomyId}`);
  },

  inviteUser(payload: {
    email: string;
    name?: string;
    role_ids: number[];
    assigned_content_ids?: number[];
    expires_in_hours?: number;
  }) {
    return request<{ invitation: AdminInvitation; accept_url: string }>(
      "POST",
      "/admin/users/invite",
      { data: payload },
    );
  },

  updateUser(
    userId: number,
    payload: {
      name: string;
      email: string;
      status: "active" | "suspended";
      role_ids: number[];
      assigned_content_ids?: number[];
      preferred_locale?: "en" | "ro" | "ru";
      is_test_account?: boolean;
    },
  ) {
    return request<{ user: AdminUser }>("PATCH", `/admin/users/${userId}`, {
      data: payload,
    });
  },
  verifyUserEmail(userId: number) {
    return request<{ user: AdminUser; already_verified: boolean }>(
      "PATCH",
      `/admin/users/${userId}/verify-email`,
    );
  },
  adjustUserWallet(
    userId: number,
    payload: {
      operation: "add" | "set";
      amount: number;
      reason?: string;
    },
  ) {
    return request<{
      user: AdminUser;
      wallet: NonNullable<AdminUser["wallet"]>;
      previous_balance: number;
      difference: number;
    }>("PATCH", `/admin/users/${userId}/wallet`, { data: payload });
  },

  createRole(payload: {
    name: string;
    description?: string;
    admin_panel_access: boolean;
    permission_ids: number[];
  }) {
    return request<{ role: AdminRole }>("POST", "/admin/roles", { data: payload });
  },

  updateRole(
    roleId: number,
    payload: {
      name: string;
      description?: string;
      admin_panel_access: boolean;
      permission_ids: number[];
    },
  ) {
    return request<{ role: AdminRole }>("PATCH", `/admin/roles/${roleId}`, {
      data: payload,
    });
  },

  updateProfile(payload: {
    name: string;
    email: string;
    preferred_locale?: "en" | "ro" | "ru";
    avatar_url?: string;
  }) {
    return request<{ user: AdminUser }>("PUT", "/settings/profile", {
      data: payload,
    });
  },

  updatePassword(payload: {
    current_password: string;
    password: string;
    password_confirmation: string;
  }) {
    return request<{ message: string }>("PUT", "/settings/password", {
      data: payload,
    });
  },

  // === Coupons ===
  getCoupons(query?: { q?: string }) {
    const qs = query?.q ? `?q=${encodeURIComponent(query.q)}` : "";
    return request<{
      items: Array<{
        id: number;
        code: string;
        name: string;
        description: string | null;
        discount_type: "percent" | "fixed" | "free_access";
        discount_value: number;
        currency: string;
        max_redemptions: number | null;
        redemptions_count: number;
        per_user_limit: number;
        starts_at: string | null;
        ends_at: string | null;
        is_active: boolean;
        is_currently_valid: boolean;
        applicable_content_ids: number[] | null;
        applicable_offer_ids: number[] | null;
        created_at: string | null;
      }>;
      pagination: { page: number; per_page: number; total: number };
    }>("GET", `/admin/coupons${qs}`);
  },
  createCoupon(payload: Record<string, unknown>) {
    return request<{ coupon: unknown }>("POST", "/admin/coupons", { data: payload });
  },
  updateCoupon(id: number, payload: Record<string, unknown>) {
    return request<{ coupon: unknown }>("PATCH", `/admin/coupons/${id}`, { data: payload });
  },
  deleteCoupon(id: number) {
    return request<void>("DELETE", `/admin/coupons/${id}`);
  },

  // === Titulari (rights holders; stored as content creators) ===
  getContentCreators() {
    return request<{ items: RightsHolder[] }>("GET", "/admin/content-creators");
  },
  createContentCreator(payload: Record<string, unknown>) {
    return request<{ creator: unknown } & HolderAccessResult>("POST", "/admin/content-creators", { data: payload });
  },
  /** Creates the titular's account: emailed invitation, or a direct link if the email already has an account. */
  inviteHolderAccess(id: number, payload: { email?: string | null; name?: string | null } = {}) {
    return request<HolderAccessResult>("POST", `/admin/content-creators/${id}/access/invite`, { data: payload });
  },
  resendHolderAccess(id: number) {
    return request<HolderAccessResult>("POST", `/admin/content-creators/${id}/access/resend`);
  },
  linkHolderAccess(id: number, userId: number) {
    return request<HolderAccessResult>("POST", `/admin/content-creators/${id}/access/link`, { data: { user_id: userId } });
  },
  /** Unlinks the account (kept) and cancels a pending invitation. */
  unlinkHolderAccess(id: number) {
    return request<HolderAccessResult>("DELETE", `/admin/content-creators/${id}/access`);
  },
  updateContentCreator(id: number, payload: Record<string, unknown>) {
    return request<{ creator: unknown }>("PATCH", `/admin/content-creators/${id}`, { data: payload });
  },
  deleteContentCreator(id: number) {
    return request<void>("DELETE", `/admin/content-creators/${id}`);
  },
  getCreatorStatements(creatorId: number) {
    return request<{
      creator_id: number;
      items: Array<{
        id: number;
        month: string;
        revenue_usd: number;
        costs_usd: number;
        payout_usd: number;
        profit_usd: number;
        is_locked: boolean;
      }>;
    }>("GET", `/admin/content-creators/${creatorId}/statements`);
  },
  getCreatorStatementDetail(creatorId: number, statementId: number) {
    return request<{
      statement: {
        id: number;
        month: string;
        revenue_usd: number;
        costs_usd: number;
        payout_usd: number;
        profit_usd: number;
        is_locked: boolean;
        platform_fee_percent: number;
      };
      items: Array<{
        id: number;
        content_id: number;
        title: string;
        format: string | null;
        views: number;
        watch_time_seconds: number;
        bandwidth_gb: number;
        revenue_usd: number;
        storage_cost_usd: number;
        delivery_cost_usd: number;
        drm_cost_usd: number;
        costs_usd: number;
        payout_usd: number;
        profit_usd: number;
      }>;
    }>("GET", `/admin/content-creators/${creatorId}/statements/${statementId}`);
  },

  // === Watch parties ===
  getWatchParties() {
    return request<{
      items: Array<{
        id: number;
        content_id: number;
        content_title: string | null;
        title: string;
        room_code: string;
        scheduled_start_at: string | null;
        actual_start_at: string | null;
        ended_at: string | null;
        status: string;
        is_public: boolean;
        chat_enabled: boolean;
        max_participants: number | null;
        created_at: string | null;
      }>;
    }>("GET", "/admin/watch-parties");
  },
  createWatchParty(payload: {
    content_id: number;
    title: string;
    scheduled_start_at: string;
    is_public?: boolean;
    chat_enabled?: boolean;
    max_participants?: number;
  }) {
    return request<{ party: unknown }>("POST", "/admin/watch-parties", { data: payload });
  },
  startWatchParty(id: number) {
    return request<{ party: unknown }>("POST", `/admin/watch-parties/${id}/start`);
  },
  endWatchParty(id: number) {
    return request<{ party: unknown }>("POST", `/admin/watch-parties/${id}/end`);
  },
  deleteWatchParty(id: number) {
    return request<void>("DELETE", `/admin/watch-parties/${id}`);
  },

  // === Ad campaign stats ===
  getAdCampaignStats(campaignId: number, days = 30) {
    return request<{
      campaign: {
        id: number;
        name: string;
        company_name: string | null;
        placement: string;
        status: string;
        bid_amount: number;
        click_through_url: string | null;
        is_active: boolean;
        starts_at: string | null;
        ends_at: string | null;
        rollups: {
          impressions: number;
          completes: number;
          clicks: number;
          skips: number;
          ctr: number;
          completion_rate: number;
        };
      };
      events_chart: Array<{ event: string; count: number }>;
      country_chart: Array<{ country: string; count: number; percent: number }>;
      daily_chart: Array<{ date: string } & AdReportTotals>;
      period: { days: number; from: string; to: string };
      period_totals: AdReportTotals;
      platform_chart: Array<{ platform: string } & AdReportTotals>;
      content_chart: Array<{ content_id: number | null; title: string | null } & AdReportTotals>;
    }>("GET", `/admin/ad-campaigns/${campaignId}/stats?days=${days}`);
  },
  getAdCampaignEvents(campaignId: number, params?: { event_type?: string; country_code?: string; per_page?: number }) {
    const qs = new URLSearchParams();
    if (params?.event_type) qs.set("event_type", params.event_type);
    if (params?.country_code) qs.set("country_code", params.country_code);
    if (params?.per_page) qs.set("per_page", String(params.per_page));
    const suffix = qs.toString() ? `?${qs.toString()}` : "";
    return request<{
      items: Array<{
        id: number;
        event_type: string;
        country_code: string | null;
        occurred_at: string | null;
        ip_address: string | null;
        playback_session_id: string | null;
        content_id: number | null;
      }>;
      pagination: { page: number; per_page: number; total: number };
    }>("GET", `/admin/ad-campaigns/${campaignId}/events${suffix}`);
  },

  /** Advertiser-facing performance report (funnel, VTR, CTR, reach). */
  adCampaignReport(campaignId: number, params?: { days?: number; from?: string; to?: string }) {
    const query = new URLSearchParams();
    if (params?.days) query.set("days", String(params.days));
    if (params?.from) query.set("from", params.from);
    if (params?.to) query.set("to", params.to);
    const suffix = query.toString() ? `?${query.toString()}` : "";

    return request<AdCampaignReport>("GET", `/admin/ad-campaigns/${campaignId}/report${suffix}`);
  },

  // === Subtitles per content ===
  getSubtitles(contentId: number) {
    return request<{
      content_id: number;
      items: Array<{
        id: number;
        locale: string;
        label: string;
        file_url: string;
        is_default: boolean;
        sort_order: number;
        content_format_id: number | null;
      }>;
    }>("GET", `/admin/content/${contentId}/subtitles`);
  },
  createSubtitle(contentId: number, payload: Record<string, unknown>) {
    return request<{ track: unknown }>("POST", `/admin/content/${contentId}/subtitles`, { data: payload });
  },
  updateSubtitle(contentId: number, trackId: number, payload: Record<string, unknown>) {
    return request<{ track: unknown }>("PATCH", `/admin/content/${contentId}/subtitles/${trackId}`, { data: payload });
  },
  deleteSubtitle(contentId: number, trackId: number) {
    return request<void>("DELETE", `/admin/content/${contentId}/subtitles/${trackId}`);
  },

  // === Availability windows per content ===
  getAvailabilityWindows(contentId: number) {
    return request<{
      content_id: number;
      items: Array<{
        id: number;
        content_format_id: number | null;
        country_code: string | null;
        is_allowed: boolean;
        starts_at: string | null;
        ends_at: string | null;
      }>;
    }>("GET", `/admin/content/${contentId}/availability`);
  },
  createAvailabilityWindow(contentId: number, payload: Record<string, unknown>) {
    return request<{ window: unknown }>("POST", `/admin/content/${contentId}/availability`, { data: payload });
  },
  updateAvailabilityWindow(contentId: number, windowId: number, payload: Record<string, unknown>) {
    return request<{ window: unknown }>("PATCH", `/admin/content/${contentId}/availability/${windowId}`, { data: payload });
  },
  deleteAvailabilityWindow(contentId: number, windowId: number) {
    return request<void>("DELETE", `/admin/content/${contentId}/availability/${windowId}`);
  },

  // === Geo distribution ===
  getGeoStats(days = 30) {
    return request<{
      days: number;
      totals: { total_views: number; unique_countries: number };
      countries: Array<{
        country: string;
        sessions: number;
        users: number;
        views: number;
        percent: number;
      }>;
    }>("GET", `/admin/geo-stats?days=${days}`);
  },

  // === Platform settings ===
  getPlatformSettings() {
    return request<{ settings: Record<string, unknown>; extra_locale_options?: Array<{ value: string; label: string }>; max_extra_locales?: number }>("GET", "/admin/platform-settings");
  },
  savePlatformSettings(settings: Record<string, unknown>) {
    return request<{ settings: Record<string, unknown> }>("PUT", "/admin/platform-settings", {
      data: { settings },
    });
  },

  // === Backups ===
  getBackups(filters: { page?: number; type?: BackupRun["type"] | ""; status?: BackupRunStatus | "" } = {}) {
    const searchParams = new URLSearchParams();
    Object.entries(filters).forEach(([key, value]) => {
      if (value !== undefined && value !== null && value !== "") {
        searchParams.set(key, String(value));
      }
    });
    const query = searchParams.toString();
    return request<BackupsResponse>("GET", `/admin/backups${query ? `?${query}` : ""}`);
  },

  getBackupRun(id: number) {
    return request<{ run: BackupRun }>("GET", `/admin/backups/${id}`);
  },

  startBackup(components?: BackupComponent[]) {
    return request<{ run: BackupRun }>("POST", "/admin/backups", { data: components ? { components } : {} });
  },

  updateBackupRun(id: number, payload: { is_locked?: boolean; note?: string | null }) {
    return request<{ run: BackupRun }>("PATCH", `/admin/backups/${id}`, { data: payload });
  },

  deleteBackupRun(id: number, withRemote: boolean) {
    return request<{ message: string }>("DELETE", `/admin/backups/${id}?with_remote=${withRemote ? 1 : 0}`);
  },

  startRestoreTest(id: number, component: "database" | "analytics") {
    return request<{ run: BackupRun }>("POST", `/admin/backups/${id}/restore-test`, { data: { component } });
  },

  getBackupDownloadLink(id: number, file: string) {
    return request<{ url: string }>("POST", `/admin/backups/${id}/download-link`, { data: { file } });
  },

  getPreMigrationDownloadLink(file: string) {
    return request<{ url: string }>("POST", "/admin/backups/pre-migration/download-link", { data: { file } });
  },

  updateBackupSettings(payload: BackupSettingsPayload) {
    return request<BackupsResponse>("PUT", "/admin/backups/settings", { data: payload });
  },

  testBackupRemote(destination?: string) {
    return request<{ ok: boolean; message: string }>("POST", "/admin/backups/settings/test-remote", {
      data: destination ? { destination } : {},
    });
  },

  testBackupNotification() {
    return request<{ ok: boolean; message: string }>("POST", "/admin/backups/settings/test-notification");
  },

  // === Bunny health check ===
  getBunnyHealth() {
    return request<{
      summary: {
        total: number;
        passing: number;
        failing: number;
        skipped: number;
        status: "healthy" | "degraded" | "down";
      };
      probes: Array<{
        id: string;
        label: string;
        required: boolean;
        status: "pass" | "fail" | "skipped";
        detail: string | null;
        latency_ms: number | null;
      }>;
    }>("GET", "/admin/bunny/health");
  },
};

/** Event counts for one slice of an ad campaign report (rates are percents). */
export interface AdReportTotals {
  impressions: number;
  starts: number;
  first_quartile: number;
  midpoint: number;
  third_quartile: number;
  completes: number;
  clicks: number;
  skips: number;
  completion_rate: number;
  ctr: number;
}

export type AdCampaignStatsResponse = Awaited<ReturnType<typeof adminApi.getAdCampaignStats>>;

/** A slice of sales grouped by one dimension (day, country, quality…). */
export interface FinanceDimensionRow {
  label: string;
  purchases: number;
  amount: number;
}

export interface FinanceReportResponse {
  period: { from: string; to: string };
  generated_by: string | null;
  scope: { is_holder: boolean };
  summary: {
    purchases: number;
    buyers: number;
    films_sold: number;
    refunds: number;
    without_holder: number;
    gross_amount: number;
    vat_amount: number;
    net_ex_vat_amount: number;
    holder_gross_amount: number;
    withholding_amount: number;
    holder_net_amount: number;
    platform_share_amount: number;
    refund_amount: number;
    domestic_amount: number;
    export_amount: number;
    needs_review: number;
    currency: string;
  };
  by_film: Array<{
    content_id: number | null;
    title: string | null;
    purchases: number;
    buyers: number;
    gross_amount: number;
    vat_amount: number;
    net_ex_vat_amount: number;
    platform_share_amount: number;
    holder_gross_amount: number;
    withholding_amount: number;
    net_payable_amount: number;
    refund_amount: number;
    returned?: number;
    base_amount?: number;
    share_percents?: number[];
    holders: string[];
  }>;
  /** From what viewers paid to what holders receive (returned, promo, store fees, VAT out). */
  money_flow?: {
    gross_amount: number;
    returned_amount: number;
    returned_count: number;
    promo_amount: number;
    paid_amount: number;
    app_store_amount: number;
    bank_amount: number;
    store_commission_amount: number;
    fx_cost_amount: number;
    bank_fees_amount: number;
    vat_amount: number;
    distribution_base_amount: number;
    holder_gross_amount: number;
    withholding_amount: number;
    holder_net_amount: number;
    platform_share_amount: number | null;
  };
  /** The recovery schema behind the holder report (spec §14): every step, every row, the settlement. */
  recovery?: RecoveryReport;
  /** How viewers paid: card, Apple Pay, Google Pay, MIA, App Store, bonus. */
  by_channel?: Array<{
    channel: string;
    label: string;
    purchases: number;
    amount: number;
    store_fees_amount: number;
    bank_fees_amount: number;
    counted_amount: number;
  }>;
  by_holder: Array<{
    name: string | null;
    person_type: string | null;
    is_vat_registered: boolean;
    share_percent: number | null;
    films: string[];
    purchases: number;
    gross_amount: number;
    gross_share_amount: number;
    withholding_amount: number;
    net_payable_amount: number;
  }>;
  timeline: FinanceDimensionRow[];
  countries: FinanceDimensionRow[];
  markets: FinanceDimensionRow[];
  qualities: FinanceDimensionRow[];
  durations: FinanceDimensionRow[];
  payment_methods: FinanceDimensionRow[];
  transactions: Array<{
    purchased_at: string | null;
    film: string | null;
    offer: string | null;
    quality: string | null;
    rental_days: number | null;
    rental_hours?: number | null;
    access_type?: string;
    access_label?: string;
    country_code: string | null;
    market: string | null;
    payment_method: string | null;
    gross_amount: number;
    vat_amount: number;
    platform_share_amount: number;
    holder_share_amount: number;
    holders: string;
    refund_amount: number;
    returned?: boolean;
    promo_amount?: number;
    store_fees_amount?: number;
    share_percent?: number | null;
    calculation_status: string;
  }>;
  top_ups: {
    count: number;
    amount: number;
    payers: number;
    refunded_count: number;
    refunded_amount: number;
    net_amount?: number;
    currency: string;
  } | null;
  costs: {
    months: string[];
    usd_to_mdl_rate: number;
    items: Array<{
      month: string;
      title: string;
      quality: string | null;
      views: number;
      watch_hours: number;
      bandwidth_gb: number;
      storage_cost_usd: number;
      delivery_cost_usd: number;
      drm_cost_usd: number;
      revenue_usd: number;
      profit_usd: number;
    }>;
  };
}

export type RecoveryHolder = {
  id: number; code: string | null; name: string; company_name: string | null;
  person_type: "PF" | "PJ" | null; tax_residency: string | null;
  vat_status: "payer" | "non_payer" | "not_applicable" | null; vat_deductible: boolean | null;
  invoice_vat_rate: number; withholding_rate: number; tax_identifier: string | null; iban: string | null;
  min_payout: number; fiscal_effective_from: string | null; diagnostics: string[];
  fiscal_periods?: RecoveryFiscalPeriod[];
} & Partial<RecoveryAudience>;
/** Viewers and purchases (persistent pseudonyms per titular). */
export interface RecoveryAudience {
  viewers: number; paying_viewers: number; purchases: number; refunded_purchases: number; bonus_only_purchases: number;
}
/** A stretch of the period with the same fiscal status, contract shares and legal parameters. */
export interface RecoveryFiscalPeriod {
  from: string; to: string; person_type: "PF" | "PJ" | null; tax_residency: string | null;
  vat_status: "payer" | "non_payer" | "not_applicable" | null; invoice_vat_rate: number; withholding_rate: number; domestic_vat_rate: number;
  shares: Array<{ contract_code: string | null; content_id: number; film: string | null; share: number }>;
  purchases: number; monetary_net: number; distribution_base: number; remuneration: number; invoice_vat: number;
  withholding: number; net: number; platform_contract_share: number;
}
export interface RecoveryFiscalVersion {
  key: string; holder_id: number; effective_from: string | null; effective_until: string | null;
  person_type: "PF" | "PJ" | null; tax_residency: string | null; vat_status: "payer" | "non_payer" | "not_applicable" | null;
  vat_deductible: boolean | null; invoice_vat_rate: number; withholding_rate: number;
}
export interface RecoveryContractVersion {
  key: string; code: string; holder_id: number; content_id: number; share: number;
  effective_from: string | null; effective_until: string | null; contract_reference: string | null;
}
export interface RecoveryRow {
  transaction_id: string; purchased_at: string | null; content_id: number | null; film: string | null;
  holder_id: number | null; contract_code?: string | null; contract_version_key?: string | null; fiscal_version_key?: string | null;
  contract_reference: string | null; person_type: string | null; tax_residency: string | null;
  vat_payer: "DA" | "NU" | null; vat_deductible: "DA" | "NU" | null; regime: "RM" | "EXPORT" | null;
  price: number; bonus: number; refund: number; store_commission: number; fx_cost: number; other_deductions: number;
  vat_base: number; vat_rate: number; vat_collected: number; store_vat_base: number; store_vat: number; share: number | null; invoice_vat_rate: number; withholding_rate: number;
  vat_excluded: number; distribution_base: number; remuneration: number; invoice_vat: number; invoice_total: number; vat_deductible_amount: number;
  withholding: number; net: number; aggregator_share: number; aggregator_result: number;
  validation: string; validation_label: string | null; channel: string | null; settlement: "settled" | "pending";
  status: "completed" | "returned"; viewer: string | null; offer: string | null; quality: string | null;
  access_type?: string; access_duration?: string; access_label?: string; bonus_only?: boolean;
}
export interface RecoveryStatement {
  holder: { id: number; code: string | null; name: string }; month: string;
  previous_balance: number; current_net: number; current_adjustments: number; paid_in_month: number; total: number;
  pending_settlement: number; exigible: number; min_payout: number; contract_ended: boolean; unvalidated_sales: number;
  available: number; paid_for_month: number; remaining_to_pay: number; carried_over: number; carried_over_after_payment: number;
  below_minimum: boolean; fiscal_document_received: boolean;
}
export interface RecoveryReport {
  parameters: {
    vat_rate: number; bonus_in_vat_base: boolean; unknown_country_regime: string; foreign_country_regime: string; store_remits_vat: boolean;
    min_payout: number; calculation_version: string;
  };
  holders: RecoveryHolder[];
  waterfall: {
    domestic_amount: number; export_amount: number; unclassified_amount: number; price: number; bonus: number; refund: number;
    monetary_net: number; store_commission: number; fx_cost: number; other_deductions: number; deductions: number;
    vat_collected: number; vat_excluded: number; distribution_base: number; remuneration: number; invoice_vat: number;
    invoice_total: number; store_vat: number; vat_deductible: number; withholding: number; net: number; aggregator_share: number | null; aggregator_result: number | null;
    adjustments_net: number; share_percents: number[]; unvalidated: number; without_contract: number;
    platform_contract_share?: number;
  } & RecoveryAudience;
  fiscal_versions?: RecoveryFiscalVersion[];
  contract_versions?: RecoveryContractVersion[];
  films: Array<{
    content_id: number; title: string; holders: string[]; share_percents: number[]; purchases: number; gross_amount: number;
    domestic_amount: number; export_amount: number; bonus_amount: number; refund_amount: number; deductions_amount: number;
    distribution_base_amount: number; remuneration_amount: number; invoice_vat_amount: number; invoice_total_amount: number; withholding_amount: number;
    net_amount: number; aggregator_share_amount: number; unvalidated: number; returned: number;
  }>;
  rows: RecoveryRow[];
  adjustments: Array<{ month: string; original_month: string | null; kind: string; film: string | null; holder_id: number | null; reason: string | null; price: number; refund: number; vat_collected: number; distribution_base: number; remuneration: number; withholding: number; net: number }>;
  settlements: RecoveryStatement[];
}
