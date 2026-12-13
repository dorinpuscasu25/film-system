export interface AdminRole {
  id: number;
  name: string;
  description: string | null;
  is_system: boolean;
  is_default: boolean;
  admin_panel_access: boolean;
  permission_codes: string[];
  permission_ids: number[];
}

export interface AdminPermission {
  id: number;
  code: string;
  name: string;
  group: string;
  description: string | null;
  is_system: boolean;
}

export type BulkDeleteUsersSkipReason = "self" | "already_deleted" | "not_found" | "forbidden" | "last_admin";

export interface BulkDeleteUsersResult {
  deleted_ids: number[];
  skipped: Array<{
    id: number;
    email: string | null;
    reason: BulkDeleteUsersSkipReason;
    message: string;
  }>;
}

export interface AdminUser {
  id: number;
  holders?: HolderRef[];
  phone?: string | null;
  billing_address?: { full_name?: string | null; city?: string | null; postal_code?: string | null; address_line1?: string | null; address_line2?: string | null } | null;
  name: string;
  email: string;
  email_verified_at: string | null;
  preferred_locale: "en" | "ro" | "ru";
  status: "active" | "suspended" | "pending_verification";
  is_test_account?: boolean;
  avatar_url: string | null;
  last_seen_at: string | null;
  created_at: string | null;
  roles: AdminRole[];
  permission_codes: string[];
  admin_panel_access: boolean;
  content_scope_assigned: boolean;
  assigned_content_ids: number[];
  assigned_contents: Array<{
    id: number;
    title: string | null;
    slug: string | null;
  }>;
  wallet: {
    id: number;
    currency: string;
    balance_amount: number;
    updated_at: string | null;
  } | null;
}

export interface AdminInvitation {
  id: number;
  content_creator?: HolderRef | null;
  email: string;
  name: string | null;
  status: "pending" | "accepted" | "expired" | "cancelled";
  role_ids: number[];
  role_names: string[];
  assigned_content_ids: number[];
  expires_at: string | null;
  accepted_at: string | null;
  created_at: string | null;
}

export interface DashboardStats {
  users_total: number;
  admins_total: number;
  roles_total: number;
  pending_invitations: number;
  total_revenue_amount: number;
  period_revenue_amount: number;
  orders_total: number;
  period_orders_count: number;
  paid_orders_count: number;
  free_claims_count: number;
  unique_buyers_count: number;
  average_order_value: number;
  active_entitlements_count: number;
  wallet_balance_total: number;
  total_views: number;
  total_watch_time_seconds: number;
  total_bandwidth_gb: number;
  current_month_costs_usd: number;
  current_month_profit_usd: number;
}

export interface DashboardRange {
  value: "7days" | "30days" | "3months";
  label: string;
  days: number;
  from: string;
  to: string;
}

export interface DashboardBreakdown {
  rental_orders_count: number;
  lifetime_orders_count: number;
  free_orders_count: number;
  rental_revenue_amount: number;
  lifetime_revenue_amount: number;
}

export interface DashboardTimelinePoint {
  date: string;
  label: string;
  revenue_amount: number;
  orders_count: number;
  free_claims_count: number;
}

export interface DashboardTransactionUser {
  id: number | null;
  name: string | null;
  email: string | null;
}

export interface DashboardTransactionContent {
  id: number;
  slug: string;
  title: string;
  type: AdminContentType;
  poster_url: string | null;
}

export interface DashboardTransactionOffer {
  id: number | null;
  name: string | null;
  quality: string | null;
  offer_type: AdminOfferType | null;
}

export interface DashboardTransaction {
  id: number;
  type: "purchase" | "refund" | "top_up" | "welcome_bonus" | "adjustment";
  type_label: string;
  amount: number;
  amount_absolute: number;
  balance_after: number;
  currency: string;
  description: string | null;
  platform_amount: number;
  own_amount: number;
  platform_percent: number;
  funding_source: string | null;
  channel_label?: string | null;
  returnable?: boolean;
  is_purchase_return?: boolean;
  access_location: "moldova" | "outside_moldova" | null;
  access_location_label: string;
  processed_at: string | null;
  user: DashboardTransactionUser;
  content: DashboardTransactionContent | null;
  offer: DashboardTransactionOffer;
}

export interface DashboardTopTitle {
  content_id: number | null;
  slug: string | null;
  title: string;
  type: AdminContentType | null;
  poster_url: string | null;
  orders_count: number;
  paid_orders_count: number;
  free_claims_count: number;
  unique_buyers_count: number;
  revenue_amount: number;
}

export interface DashboardSummary {
  catalog_titles_total: number;
  published_titles_total: number;
  buyers_total: number;
}

export interface DashboardAnalyticsTimelinePoint {
  date: string;
  label: string;
  views: number;
  watch_time_seconds: number;
  bandwidth_gb: number;
}

export interface DashboardCountryBreakdown {
  country_code: string;
  views: number;
  watch_time_seconds: number;
  bandwidth_gb: number;
}

export interface DashboardCostOverview {
  storage_cost_usd: number;
  delivery_cost_usd: number;
  drm_cost_usd: number;
  revenue_usd: number;
  profit_usd: number;
}

export interface DashboardResponse {
  range: DashboardRange;
  stats: DashboardStats;
  breakdown: DashboardBreakdown;
  sales_timeline: DashboardTimelinePoint[];
  recent_transactions: DashboardTransaction[];
  recent_sales: DashboardTransaction[];
  top_titles: DashboardTopTitle[];
  summary: DashboardSummary;
  analytics_timeline: DashboardAnalyticsTimelinePoint[];
  country_breakdown: DashboardCountryBreakdown[];
  cost_overview: DashboardCostOverview;
}

export interface AnalyticsFilters {
  range?: "7days" | "30days" | "3months";
  from?: string;
  to?: string;
  content_id?: number | null;
  genre_id?: number | null;
  country_code?: string;
  administrative_area?: string;
  group_by?: "day" | "month";
}

export interface AnalyticsFilterOption {
  value: number | string;
  label: string;
}

export interface AnalyticsTimelinePoint {
  period: string;
  label: string;
  revenue_amount: number;
  sales_count: number;
  orders_count: number;
  views_count: number;
  sessions_count: number;
  watch_time_seconds: number;
}

export interface AnalyticsContentPerformance {
  content_id: number;
  slug: string | null;
  title: string;
  type: AdminContentType;
  poster_url: string | null;
  genres: string[];
  revenue_amount: number;
  sales_count: number;
  orders_count: number;
  free_claims_count: number;
  unique_buyers_count: number;
  views_count: number;
  sessions_count: number;
  unique_viewers_count: number;
  watch_time_seconds: number;
  bandwidth_gb: number;
}

export interface AnalyticsCountryBreakdown {
  country_code: string;
  views_count: number;
  watch_time_seconds: number;
  bandwidth_gb: number;
  sales_count: number;
  revenue_amount: number;
}

export interface AnalyticsResponse {
  range: {
    value: "7days" | "30days" | "3months" | "custom";
    from: string;
    to: string;
    group_by: "day" | "month";
    days: number;
  };
  stats: {
    revenue_amount: number;
    sales_count: number;
    orders_count: number;
    free_claims_count: number;
    unique_buyers_count: number;
    views_count: number;
    sessions_count: number;
    unique_viewers_count: number;
    watch_time_seconds: number;
    bandwidth_gb: number;
    content_count: number;
  };
  timeline: AnalyticsTimelinePoint[];
  content_performance: AnalyticsContentPerformance[];
  country_breakdown: AnalyticsCountryBreakdown[];
  filters: {
    applied: {
      content_id: number | null;
      genre_id: number | null;
      country_code: string | null;
      administrative_area: string | null;
    };
    options: {
      contents: AnalyticsFilterOption[];
      genres: AnalyticsFilterOption[];
      countries: AnalyticsFilterOption[];
      regions: AnalyticsFilterOption[];
    };
  };
  currency: string;
  scope: {
    is_content_scoped: boolean;
    content_ids: number[];
  };
}

export interface CostSettingsVersion {
  id: number;
  storage_cost_per_gb_day: number;
  delivery_cost_per_gb: number;
  drm_cost_per_license: number;
  usd_to_mdl_rate: number;
  effective_from: string | null;
  effective_until: string | null;
  is_active: boolean;
  created_at: string | null;
}

export interface VideoMonthlyCostItem {
  id: number;
  content_id: number | null;
  content_title: string | null;
  quality: string | null;
  month: string;
  storage_cost_usd: number;
  delivery_cost_usd: number;
  drm_cost_usd: number;
  revenue_usd: number;
  profit_usd: number;
  is_locked: boolean;
}

export interface CreatorStatementItem {
  id: number;
  creator_id: number | null;
  creator_name: string | null;
  month: string;
  revenue_usd: number;
  costs_usd: number;
  payout_usd: number;
  profit_usd: number;
  is_locked: boolean;
}

export interface CostSettingsCreatorOption {
  id: number;
  name: string;
  email: string | null;
  company_name: string | null;
}

export interface CostSettingsResponse {
  current: CostSettingsVersion | null;
  versions: CostSettingsVersion[];
  monthly_costs: VideoMonthlyCostItem[];
  creator_statements: CreatorStatementItem[];
  creators: CostSettingsCreatorOption[];
}

export interface CostSettingsPayload {
  storage_cost_per_gb_day: number;
  delivery_cost_per_gb: number;
  drm_cost_per_license: number;
  usd_to_mdl_rate: number;
}

export interface ContentFinancialsRow {
  format_id: number | null;
  quality: string | null;
  format_type: string | null;
  storage_cost_usd: number;
  delivery_cost_usd: number;
  drm_cost_usd: number;
  revenue_usd: number;
  profit_usd: number;
  is_locked: boolean;
}

export interface ContentFinancialsTotals {
  storage_cost_usd: number;
  delivery_cost_usd: number;
  drm_cost_usd: number;
  revenue_usd: number;
  profit_usd: number;
}

export interface ContentFinancialsMonth {
  month: string;
  rows: ContentFinancialsRow[];
  totals: ContentFinancialsTotals;
}

export interface FinancialSummaryMonthlyChartItem {
  month: string;
  total_cost_mdl: number;
  revenue_mdl: number;
  profit_mdl: number;
}

export interface FinancialSummaryTopMovie {
  content_id: number;
  title: string | null;
  slug: string | null;
  poster_url: string | null;
  cost_mdl: number;
  revenue_mdl: number;
  profit_mdl: number;
}

export interface FinancialSummaryResponse {
  currency: string;
  usd_to_mdl_rate: number;
  current_month: { label: string; cost_mdl: number };
  previous_month: { label: string; cost_mdl: number };
  total_costs_mdl: number;
  total_revenue_mdl: number;
  total_profit_mdl: number;
  monthly_chart: FinancialSummaryMonthlyChartItem[];
  top_movies_current_month: FinancialSummaryTopMovie[];
}

export interface ContentFinancialsResponse {
  content_id: number;
  content_title: string | null;
  usd_to_mdl_rate: number;
  months: ContentFinancialsMonth[];
  totals: ContentFinancialsTotals;
  totals_mdl: {
    storage_cost: number;
    delivery_cost: number;
    drm_cost: number;
    total_cost: number;
    revenue: number;
    profit: number;
  };
  sales_count: number;
  offers: Array<{
    id: number;
    quality: string;
    price: number;
    currency: string;
    is_active: boolean;
  }>;
  formats: Array<{
    id: number;
    quality: string;
    format_type: string;
    bunny_library_id: string;
    bunny_video_id: string;
    is_active: boolean;
  }>;
}

export interface ExportJobItem {
  id: number;
  format: string;
  scope: string;
  status: string;
  file_path: string | null;
  file_name?: string | null;
  mime_type?: string | null;
  error_message?: string | null;
  filters: Record<string, unknown>;
  requested_by: string | null;
  created_at: string | null;
  meta?: {
    file_name?: string | null;
    mime_type?: string | null;
    error_message?: string | null;
    row_count?: number;
  };
}

export interface ExportJobsResponse {
  items: ExportJobItem[];
}

export interface ExportJobPayload {
  /** The API also accepts "xlsx" and "csv" for data exports. */
  format: "excel" | "xlsx" | "csv" | "pdf" | "json";
  scope: string;
  filters?: Record<string, unknown>;
}

/** Filters accepted by the "ads-campaign" export scope. */
export interface AdsCampaignExportFilters {
  campaign_id?: number;
  from?: string;
  to?: string;
}

export interface PaymentRefundItem {
  id: string;
  amount: number;
  currency: string;
  reason: string;
  status: "requested" | "succeeded" | "failed";
  kind?: "refund" | "manual_refund" | "chargeback" | string;
  external_reference?: string | null;
  provider_status: string | null;
  provider_order_id: string | null;
  provider_checkout_id: string;
  provider_rrn: string;
  processed_at: string | null;
  created_at: string | null;
}

export interface PaymentTopUpItem {
  id: string;
  amount: number;
  currency: string;
  status: "pending" | "redirect_created" | "processing" | "paid" | "failed" | "canceled" | "refunded";
  provider?: "pay_filmoteca" | "mia" | string;
  payment_method?: "card" | "mia" | string;
  provider_reference?: string | null;
  channel?: string | null;
  channel_label?: string | null;
  card_brand?: string | null;
  card_last4?: string | null;
  provider_status: string | null;
  provider_order_id: string | null;
  provider_checkout_id: string | null;
  provider_rrn: string | null;
  /** MIA allows a single refund per payment. */
  refund_policy?: {
    single_refund_only: boolean;
    locked: boolean;
    minimum_amount: number;
    api_refund_available?: boolean;
    not_yet_returned?: number;
  };
  billing_address: {
    full_name?: string | null;
    country_code?: string | null;
    administrative_area?: string | null;
    city?: string | null;
    postal_code?: string | null;
    address_line1?: string | null;
    address_line2?: string | null;
  } | null;
  refunded_amount: number;
  refundable_amount: number;
  own_credit_balance: number;
  credited_at: string | null;
  created_at: string | null;
  updated_at: string | null;
  user: {
    id: number | null;
    name: string | null;
    email: string | null;
  };
  refunds: PaymentRefundItem[];
}

export interface PaymentTopUpsResponse {
  items: PaymentTopUpItem[];
}

export interface AccountingFilters {
  from?: string;
  to?: string;
  country_code?: string;
  administrative_area?: string;
  market?: "all" | "domestic" | "international";
  direction?: "all" | "inflow" | "outflow";
  status?: string;
  search?: string;
  channel?: string;
  page?: number;
  per_page?: number;
}

export interface AccountingTransactionItem {
  id: string;
  source_id: string;
  source_type: "top_up" | "refund" | "app_store";
  direction: "inflow" | "outflow";
  direction_label: string;
  status: string;
  is_accounted: boolean;
  amount: number;
  signed_amount: number;
  currency: string;
  processed_at: string | null;
  description: string | null;
  provider?: string | null;
  channel?: string | null;
  channel_label?: string | null;
  card_brand?: string | null;
  card_last4?: string | null;
  kind?: string | null;
  kind_label?: string | null;
  external_reference?: string | null;
  paid_amount?: number | null;
  paid_currency?: string | null;
  provider_order_id: string | null;
  provider_checkout_id: string | null;
  provider_rrn: string | null;
  user: {
    id: number | null;
    name: string | null;
    email: string | null;
  };
  billing: {
    full_name: string | null;
    country_code: string | null;
    administrative_area: string | null;
    city: string | null;
    postal_code: string | null;
    address_line1: string | null;
    address_line2: string | null;
    market: "domestic" | "international" | "unknown";
    market_label: string;
  };
}

export interface AccountingTransactionsResponse {
  items: AccountingTransactionItem[];
  summary: {
    gross_inflow: number;
    refunds: number;
    net_inflow: number;
    accounted_transactions: number;
    domestic_transactions: number;
    international_transactions: number;
    currency: string;
    by_channel?: Array<{ channel: string; label: string; inflow: number; outflow: number; net: number; transactions: number }>;
  };
  options: {
    channels?: AnalyticsFilterOption[];
    countries: AnalyticsFilterOption[];
    regions: AnalyticsFilterOption[];
    statuses: AnalyticsFilterOption[];
  };
  pagination: {
    page: number;
    per_page: number;
    total: number;
    last_page: number;
  };
  applied_filters: AccountingFilters;
}

export interface PaymentRefundPayload {
  amount: number;
  reason: string;
}

export interface ManualRefundPayload {
  kind: "manual_refund" | "chargeback";
  amount: number;
  reason: string;
  external_reference?: string;
}

export interface PaymentRefundResponse {
  refund: PaymentRefundItem;
  top_up: PaymentTopUpItem;
}

export interface PlaybackOpsStats {
  purchases?: number;
  activations?: number;
  awaiting_activation?: number;
  repeat_viewings?: number;
  bandwidth_bytes?: number;
  traffic_synced_at?: string | null;
  active_streams: number;
  completed_today: number;
  total_watch_time_seconds: number;
}

export interface PlaybackOpsSession {
  id: number;
  user_name: string | null;
  user_email: string | null;
  content_title: string | null;
  quality: string | null;
  country_code: string | null;
  device_type: string | null;
  status: string;
  started_at: string | null;
  ended_at: string | null;
  watch_time_seconds: number;
  max_position_seconds: number;
}

export interface PlaybackOpsResponse {
  stats: PlaybackOpsStats;
  sessions: PlaybackOpsSession[];
}

export interface AdminAdCreative {
  id: number;
  name: string;
  media_url: string;
  mime_type: string | null;
  duration_seconds: number | null;
  width: number | null;
  height: number | null;
  is_active: boolean;
}

export interface AdminAdTargetingRule {
  id: number;
  country_code: string | null;
  allowed_group: string | null;
  content_id: number | null;
  content_title: string | null;
  is_include_rule: boolean;
}

export interface AdminAdCampaignStats {
  impressions: number;
  clicks: number;
  completes: number;
}

export interface AdminAdCampaign {
  id: number;
  name: string;
  company_name: string | null;
  vast_tag_url: string | null;
  click_through_url: string | null;
  placement: string;
  status: string;
  bid_amount: number;
  skip_offset_seconds: number | null;
  starts_at: string | null;
  ends_at: string | null;
  is_active: boolean;
  /** Every slot this campaign runs in; falls back to `placement` for old rows. */
  placements: string[];
  mid_roll_every_minutes: number | null;
  frequency_cap_per_session: number | null;
  frequency_cap_per_day: number | null;
  mid_roll_offset_seconds: number | null;
  target_countries: string[];
  target_groups: string[];
  target_content_ids: number[];
  target_excluded_content_ids: number[];
  /** Content maturity ratings this campaign may run against. */
  target_age_ratings: string[];
  /** Minimum profile maturity required to be shown the ad. */
  target_min_profile_rating: string | null;
  exclude_kids_profiles: boolean;
  /** web / ios / tvos / android; empty means every platform. */
  target_platforms: string[];
  creatives: AdminAdCreative[];
  targeting_rules: AdminAdTargetingRule[];
  stats: AdminAdCampaignStats;
}

export interface AdCampaignReportBreakdown {
  key: string;
  impressions: number;
  completed_views: number;
  clicks: number;
  share_percent: number;
  view_through_rate: number;
  click_through_rate: number;
}

/** Advertiser-facing performance report for one campaign. */
export interface AdCampaignReport {
  campaign: {
    id: number;
    name: string;
    company_name: string | null;
    placement: string;
    status: string;
    starts_at: string | null;
    ends_at: string | null;
  };
  period: { from: string; to: string; days: number };
  headline: {
    impressions: number;
    completed_views: number;
    clicks: number;
    unique_reach: number;
    view_through_rate: number;
    click_through_rate: number;
    skip_rate: number;
    average_completion_percent: number;
  };
  funnel: Array<{ stage: string; count: number; percent: number }>;
  by_country: AdCampaignReportBreakdown[];
  by_platform: AdCampaignReportBreakdown[];
  by_title: Array<{
    content_id: number;
    title: string;
    impressions: number;
    completed_views: number;
    view_through_rate: number;
  }>;
  daily: Array<{
    date: string;
    impressions: number;
    completed_views: number;
    clicks: number;
    skips: number;
  }>;
}

export interface AdCampaignOptionContent {
  id: number;
  title: string;
  slug: string;
}

export interface AdCampaignOptions {
  placements: string[];
  statuses: string[];
  allowed_groups: string[];
  platforms: string[];
  age_ratings: Array<{ value: string; label: string }>;
  contents: AdCampaignOptionContent[];
}

export interface AdCampaignsResponse {
  items: AdminAdCampaign[];
  options: AdCampaignOptions;
}

export interface AdCampaignPayload {
  name: string;
  company_name?: string | null;
  vast_tag_url?: string | null;
  click_through_url?: string | null;
  /** Legacy single slot; the API derives it from `placements`. */
  placement?: string;
  /** Every slot the campaign runs in: pre-roll, mid-roll, post-roll. */
  placements: string[];
  mid_roll_offset_seconds?: number | null;
  /** Repeat mid-rolls every N minutes. */
  mid_roll_every_minutes?: number | null;
  frequency_cap_per_session?: number | null;
  frequency_cap_per_day?: number | null;
  target_countries?: string[];
  target_content_ids?: number[];
  target_excluded_content_ids?: number[];
  target_age_ratings?: string[];
  target_min_profile_rating?: string | null;
  exclude_kids_profiles?: boolean;
  target_platforms?: string[];
  status: string;
  bid_amount?: number | null;
  skip_offset_seconds?: number | null;
  starts_at?: string | null;
  ends_at?: string | null;
  is_active?: boolean;
  creatives?: Array<{
    name: string;
    media_url: string;
    mime_type?: string | null;
    duration_seconds?: number | null;
    width?: number | null;
    height?: number | null;
    is_active?: boolean;
  }>;
  targeting_rules?: Array<{
    country_code?: string | null;
    allowed_group?: string | null;
    content_id?: number | null;
    is_include_rule?: boolean;
  }>;
}

export type TaxonomyLocale = "ro" | "ru" | "en";

export type TaxonomyType = "genre" | "collection" | "tag" | "badge" | "crew_role";

export interface LocalizedText {
  ro: string;
  ru: string;
  en: string;
}

/** Texts in ro/ru/en plus, for some titles, extra languages keyed by ISO code (e.g. "de"). */
export type LocalizedTextWithExtras = LocalizedText & Record<string, string>;

/** Fields a title can have in an extra language (beyond ro/ru/en). */
export type ExtraLocaleField = "title" | "tagline" | "short_description" | "description";

export interface TaxonomyLocaleOption {
  value: TaxonomyLocale;
  label: string;
}

export interface TaxonomyTypeOption {
  value: TaxonomyType;
  label: string;
}

export interface AdminTaxonomy {
  id: number;
  type: TaxonomyType;
  slug: string;
  active: boolean;
  color: string | null;
  content_count: number;
  sort_order: number;
  name: LocalizedTextWithExtras;
  description: LocalizedTextWithExtras;
  /** The element's own extra languages (beyond ro/ru/en). */
  extra_locales?: string[];
  localized_name: string;
  localized_description: string | null;
  created_at: string | null;
  updated_at: string | null;
}

/** Languages an element can get beyond ro/ru/en (from the API that lists the element). */
export interface ExtraLocaleOptions {
  extra_locale_options?: SelectOption[];
  max_extra_locales?: number;
}

export interface TaxonomyIndexResponse extends ExtraLocaleOptions {
  types: TaxonomyTypeOption[];
  locales: TaxonomyLocaleOption[];
  taxonomies: Partial<Record<TaxonomyType, AdminTaxonomy[]>>;
}

export interface TaxonomyPayload {
  type: TaxonomyType;
  slug: string;
  active: boolean;
  color?: string | null;
  content_count?: number;
  sort_order?: number;
  name: LocalizedTextWithExtras;
  description: LocalizedTextWithExtras;
  extra_locales?: string[];
}

export type HomeSectionType = "hero_slider" | "content_carousel";
export type HomeSectionSourceMode = "manual" | "dynamic";
export type HomeSectionAccessMode = "all" | "free" | "paid";
export type HomeSectionSortMode =
  | "manual"
  | "release_year_desc"
  | "release_year_asc"
  | "published_desc"
  | "imdb_desc"
  | "platform_desc"
  | "title_asc";
export type HomeSectionMatchStrategy = "any" | "all";

export interface HomeCurationBadgeOption {
  id: string;
  slug: string;
  label: string;
  color: string | null;
}

export interface HomeCurationContentOption {
  id: number;
  slug: string;
  type: AdminContentType;
  status: AdminContentStatus;
  title: string;
  original_title: string;
  release_year: number | null;
  poster_url: string | null;
  backdrop_url: string | null;
  hero_desktop_url: string | null;
  hero_mobile_url: string | null;
  lowest_price: number;
  currency: string;
  is_publicly_visible: boolean;
  visibility_reason: string | null;
  genres: string[];
  collections: string[];
  tags: string[];
  badges: HomeCurationBadgeOption[];
}

export interface HomeCurationTaxonomyOption {
  id: number;
  type: TaxonomyType;
  slug: string;
  color: string | null;
  name: LocalizedText;
  localized_name: string;
}

export interface HomeCurationRuleFilters {
  taxonomy_ids: number[];
  content_types: AdminContentType[];
  access: HomeSectionAccessMode;
  sort_mode: HomeSectionSortMode;
  matching_strategy: HomeSectionMatchStrategy;
}

export interface HomeCurationHeroSlide {
  id: string;
  content_id: number;
  active: boolean;
  sort_order: number;
  desktop_image_url: string | null;
  mobile_image_url: string | null;
  eyebrow: LocalizedTextWithExtras;
  title: LocalizedTextWithExtras;
  description: LocalizedTextWithExtras;
  primary_cta_label: LocalizedTextWithExtras;
  secondary_cta_label: LocalizedTextWithExtras;
  localized_eyebrow?: string | null;
  localized_title?: string | null;
  localized_description?: string | null;
  localized_primary_cta_label?: string | null;
  localized_secondary_cta_label?: string | null;
  content?: HomeCurationContentOption | null;
}

export interface HomeCurationSection {
  id: number | null;
  name: string;
  section_type: HomeSectionType;
  active: boolean;
  sort_order: number;
  title: LocalizedTextWithExtras;
  subtitle: LocalizedTextWithExtras;
  /** The section's own extra languages; its hero slides follow them. */
  extra_locales?: string[];
  localized_title?: string | null;
  localized_subtitle?: string | null;
  source_mode: HomeSectionSourceMode | null;
  limit: number | null;
  content_ids: number[];
  selected_content: HomeCurationContentOption[];
  rule_filters: HomeCurationRuleFilters;
  hero_slides: HomeCurationHeroSlide[];
  meta: Record<string, unknown>;
}

export interface HomeCurationOptions extends ExtraLocaleOptions {
  locales: Array<SelectOption<TaxonomyLocale>>;
  section_types: Array<SelectOption<HomeSectionType>>;
  source_modes: Array<SelectOption<HomeSectionSourceMode>>;
  sort_modes: Array<SelectOption<HomeSectionSortMode>>;
  access_modes: Array<SelectOption<HomeSectionAccessMode>>;
  matching_strategies: Array<SelectOption<HomeSectionMatchStrategy>>;
  content_types: Array<SelectOption<AdminContentType>>;
  taxonomies: Partial<Record<TaxonomyType, HomeCurationTaxonomyOption[]>>;
  contents: HomeCurationContentOption[];
}

export interface HomeCurationResponse {
  sections: HomeCurationSection[];
  options: HomeCurationOptions;
}

export type AdminContentType = "movie" | "documentary" | "short" | "animation" | "series";
export type AdminContentStatus = "draft" | "ready" | "published" | "archived";
export type AdminOfferType = "free" | "rental" | "lifetime";
export type AdminOfferAvailabilityStatus = "active" | "inactive" | "scheduled" | "expired" | "hidden_by_plan";

export interface SelectOption<TValue extends string = string> {
  value: TValue;
  label: string;
}

export interface AdminContentTaxonomyOption {
  id: number;
  type: TaxonomyType;
  slug: string;
  name: LocalizedText;
  localized_name: string;
  color: string | null;
}

export interface AdminContentCastMember {
  id: string;
  name: string;
  credit_type: string;
  credit_type_label?: string | null;
  character_name: LocalizedText;
  localized_character_name?: string | null;
  role?: string | null;
  avatar_url: string | null;
  sort_order: number;
}

export interface AdminContentCrewMember {
  id: string;
  name: string;
  credit_type: string;
  credit_type_label?: string | null;
  role_ids?: number[];
  roles?: AdminContentTaxonomyOption[];
  job_title: LocalizedText;
  localized_job_title?: string | null;
  job?: string | null;
  avatar_url: string | null;
  sort_order: number;
}

export interface AdminContentVideo {
  id: string;
  type: "trailer" | "teaser" | "clip" | "extra" | "behind_scenes" | "interview";
  title: LocalizedText;
  localized_title?: string | null;
  description: LocalizedText | null;
  localized_description?: string | null;
  video_url: string;
  thumbnail_url: string | null;
  duration_seconds: number | null;
  is_primary: boolean;
  sort_order: number;
}

export interface AdminContentEpisode {
  id: string;
  episode_number: number;
  title: LocalizedText;
  localized_title?: string | null;
  description: LocalizedText | null;
  localized_description?: string | null;
  runtime_minutes: number | null;
  thumbnail_url: string | null;
  backdrop_url: string | null;
  bunny_library_id?: string | null;
  bunny_video_id?: string | null;
  video_url: string | null;
  trailer_url: string | null;
  sort_order: number;
}

export interface AdminContentSeason {
  id: string;
  season_number: number;
  title: LocalizedText | null;
  localized_title?: string | null;
  description: LocalizedText | null;
  localized_description?: string | null;
  poster_url: string | null;
  sort_order: number;
  episodes: AdminContentEpisode[];
}

export interface AdminContentFormat {
  id: number;
  quality: string;
  format_type: "main" | "trailer";
  bunny_library_id: string;
  bunny_video_id: string;
  stream_url: string | null;
  token_path: string | null;
  drm_policy: string;
  is_active: boolean;
  is_default: boolean;
  sort_order: number;
  meta: Record<string, unknown>;
}

export interface AdminRightsWindow {
  id: number;
  content_format_id: number | null;
  content_format_quality: string | null;
  country_code: string | null;
  country_codes?: string[];
  is_allowed: boolean;
  starts_at: string | null;
  ends_at: string | null;
  meta: Record<string, unknown>;
}

export interface AdminSubtitleTrack {
  id: number;
  content_format_id: number | null;
  content_format_quality: string | null;
  locale: TaxonomyLocale;
  label: string;
  file_url: string;
  is_default: boolean;
  sort_order: number;
}

export interface AdminPremiereEvent {
  id: number;
  title: string;
  starts_at: string | null;
  ends_at: string | null;
  is_active: boolean;
  is_public: boolean;
  meta: Record<string, unknown>;
}

export interface AdminContentCreator {
  id: number;
  name: string;
  email: string | null;
  company_name: string | null;
  platform_fee_percent: number;
  assignment_role: string;
  is_primary: boolean;
}

export interface AdminUserContentOption {
  id: number;
  title: string;
  slug: string;
}

export interface AdminContent {
  id: number;
  type: AdminContentType;
  type_label?: string;
  slug: string;
  movie_id: string | null;
  default_locale: TaxonomyLocale;
  /** Extra languages this title has texts in, beyond ro/ru/en (ISO codes). */
  extra_locales?: string[];
  status: AdminContentStatus;
  original_title: string;
  title: LocalizedTextWithExtras;
  tagline: LocalizedTextWithExtras;
  short_description: LocalizedTextWithExtras;
  description: LocalizedTextWithExtras;
  editor_notes: LocalizedText;
  meta_title: LocalizedText;
  meta_description: LocalizedText;
  localized_title: string;
  localized_short_description: string | null;
  release_year: number | null;
  country_code: string | null;
  country_codes?: string[];
  country_name: string | null;
  country_names?: string[];
  /** Fetched from IMDb (OMDb) for `imdb_id`; read-only in the admin. */
  imdb_rating: number | null;
  imdb_id?: string | null;
  imdb_rating_synced_at?: string | null;
  rights_holder_id?: number | null;
  rights_holder?: { id: number; name: string; company_name: string | null; is_vat_payer: boolean } | null;
  platform_rating: number | null;
  runtime_minutes: number | null;
  age_rating: string | null;
  poster_url: string;
  backdrop_url: string;
  hero_desktop_url: string | null;
  hero_mobile_url: string | null;
  trailer_url: string | null;
  preview_images: string[];
  cast: AdminContentCastMember[];
  crew: AdminContentCrewMember[];
  videos: AdminContentVideo[];
  seasons: AdminContentSeason[];
  content_formats: AdminContentFormat[];
  price_plan_ids?: number[];
  rights_windows: AdminRightsWindow[];
  subtitle_tracks: AdminSubtitleTrack[];
  premiere_events: AdminPremiereEvent[];
  creators: AdminContentCreator[];
  creator_ids: number[];
  seasons_count: number;
  episodes_count: number;
  subtitle_locales: TaxonomyLocale[];
  available_qualities: string[];
  is_free: boolean;
  lowest_price: number;
  price_amount: number;
  currency: string;
  rental_days: number | null;
  offers_count: number;
  active_offers_count: number;
  sort_order: number;
  canonical_url: string | null;
  published_at: string | null;
  taxonomy_ids: number[];
  genres: AdminContentTaxonomyOption[];
  collections: AdminContentTaxonomyOption[];
  tags: AdminContentTaxonomyOption[];
  badges: AdminContentTaxonomyOption[];
  offers: AdminOffer[];
  created_at: string | null;
  updated_at: string | null;
}

export interface AdminContentFilters {
  types: SelectOption<AdminContentType>[];
  statuses: SelectOption<AdminContentStatus>[];
  countries: SelectOption[];
}

export interface AdminContentOptions {
  locales: TaxonomyLocaleOption[];
  /** Languages an editor can add to one title: ISO code + native name. */
  extra_locales?: SelectOption[];
  max_extra_locales?: number;
  types: SelectOption<AdminContentType>[];
  statuses: SelectOption<AdminContentStatus>[];
  countries: SelectOption[];
  age_ratings: string[];
  quality_options: string[];
  offer_types?: SelectOption<AdminOfferType>[];
  video_types?: SelectOption<AdminContentVideo["type"]>[];
  cast_credit_types?: SelectOption[];
  crew_credit_types?: SelectOption[];
  format_types?: SelectOption<AdminContentFormat["format_type"]>[];
  /** Titulari to pick from; inactive ones are listed last. */
  rights_holders?: RightsHolderOption[];
  taxonomies: Partial<Record<TaxonomyType, AdminContentTaxonomyOption[]>>;
}

export interface RightsHolderOption {
  id: number;
  name: string;
  company_name: string | null;
  idno: string | null;
  is_vat_payer: boolean;
  is_active: boolean;
}

/** A titular (rights holder, stored as a content creator). One per title. */
export interface RightsHolder {
  id: number;
  code: string | null;
  name: string;
  email: string | null;
  company_name: string | null;
  person_type: "PF" | "PJ";
  idno: string | null;
  legal_address: string | null;
  iban: string | null;
  bank_name: string | null;
  bank_swift: string | null;
  is_vat_payer: boolean;
  tax_residency: string | null;
  vat_status: "payer" | "non_payer" | "not_applicable" | null;
  vat_deductible: boolean | null;
  invoice_vat_rate: number | null;
  vat_code: string | null;
  contact_person: string | null;
  phone: string | null;
  platform_fee_percent: number;
  is_active: boolean;
  user: { id: number; name: string; email: string } | null;
  /** The titular's login account: linked user, or the pending invitation. */
  access?: HolderAccess;
  content_count: number;
  contents: Array<{ id: number; title: string }>;
}

export interface HolderAccess {
  user: { id: number; name: string; email: string; status: string; last_seen_at: string | null } | null;
  invitation: { id: number; email: string; created_at: string | null; expires_at: string | null; is_expired: boolean } | null;
}

export interface HolderAccessResult {
  access: HolderAccess;
  access_result: { mode: "invited" | "linked" | "unlinked"; accept_url: string | null } | null;
}

/** A titular an account logs in for, or an invitation was sent for. */
export interface HolderRef {
  id: number;
  code: string | null;
  name: string;
}

export interface AdminOffer {
  id: number;
  content_id: number;
  price_plan_id: number | null;
  is_hidden_by_plan?: boolean;
  content_slug: string | null;
  content_title: string | null;
  content_type: AdminContentType | null;
  poster_url: string | null;
  name: string;
  offer_type: AdminOfferType;
  offer_type_label: string;
  quality: string;
  currency: string;
  price_amount: number;
  playback_url: string | null;
  rental_days: number | null;
  rental_hours?: number | null;
  access_label: string;
  is_active: boolean;
  is_currently_available: boolean;
  availability_status: AdminOfferAvailabilityStatus;
  starts_at: string | null;
  ends_at: string | null;
  sort_order: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface AdminContentReview {
  id: number;
  content_id: number;
  content_slug: string | null;
  content_title: string | null;
  content_type: AdminContentType | null;
  user_id: number;
  user_name: string;
  user_email: string | null;
  user_avatar: string;
  rating: number;
  comment: string;
  status: "published" | "hidden";
  locale: string | null;
  /** Reports from viewers that no moderator has acted on yet. */
  open_reports_count?: number;
  report_reasons?: Record<string, number>;
  created_at: string | null;
  updated_at: string | null;
}

export interface AdminContentReviewsResponse {
  items: AdminContentReview[];
  stats: {
    total: number;
    published: number;
    hidden: number;
    reported?: number;
  };
  pagination: {
    page: number;
    per_page: number;
    total: number;
  };
}

export interface OfferPayload {
  content_id: number;
  price_plan_id?: number | null;
  name?: string;
  offer_type: AdminOfferType;
  quality: string;
  currency?: string;
  price_amount: number;
  playback_url?: string | null;
  rental_days?: number | null;
  rental_hours?: number | null;
  is_active: boolean;
  starts_at?: string | null;
  ends_at?: string | null;
  sort_order?: number;
}

export interface OfferIndexResponse {
  items: AdminOffer[];
  stats: {
    total_offers: number;
    active_offers: number;
    rental_offers: number;
    lifetime_offers: number;
  };
  filters: {
    types: SelectOption<AdminOfferType>[];
    qualities: SelectOption[];
    contents: SelectOption[];
  };
}

export interface ContentPayload {
  type: AdminContentType;
  slug: string;
  movie_id?: string | null;
  default_locale: TaxonomyLocale;
  extra_locales?: string[];
  status: AdminContentStatus;
  original_title: string;
  title: LocalizedTextWithExtras;
  tagline: LocalizedTextWithExtras;
  short_description: LocalizedTextWithExtras;
  description: LocalizedTextWithExtras;
  editor_notes: LocalizedText;
  meta_title: LocalizedText;
  meta_description: LocalizedText;
  release_year?: number | null;
  country_code?: string | null;
  country_codes?: string[];
  /** IMDb link or id (tt1234567); the rating is fetched from it on the server. */
  imdb_id?: string | null;
  /** The title's single titular; null removes it, leaving it out keeps the current one. */
  rights_holder_id?: number | null;
  platform_rating?: number | null;
  runtime_minutes?: number | null;
  age_rating?: string | null;
  poster_url: string;
  backdrop_url: string;
  hero_desktop_url?: string | null;
  hero_mobile_url?: string | null;
  trailer_url?: string | null;
  preview_images?: string[];
  cast_members?: Array<{
    id?: string;
    name: string;
    credit_type: string;
    character_name: LocalizedText;
    avatar_url?: string | null;
    sort_order?: number;
  }>;
  crew_members?: Array<{
    id?: string;
    name: string;
    credit_type: string;
    role_ids?: number[];
    job_title: LocalizedText;
    avatar_url?: string | null;
    sort_order?: number;
  }>;
  videos?: Array<{
    id?: string;
    type: AdminContentVideo["type"];
    title: LocalizedText;
    description?: LocalizedText | null;
    video_url: string;
    thumbnail_url?: string | null;
    duration_seconds?: number | null;
    is_primary?: boolean;
    sort_order?: number;
  }>;
  seasons?: Array<{
    id?: string;
    season_number: number;
    title?: LocalizedText | null;
    description?: LocalizedText | null;
    poster_url?: string | null;
    sort_order?: number;
    episodes?: Array<{
      id?: string;
      episode_number: number;
      title: LocalizedText;
      description?: LocalizedText | null;
      runtime_minutes?: number | null;
      thumbnail_url?: string | null;
      backdrop_url?: string | null;
      bunny_library_id?: string | null;
      bunny_video_id?: string | null;
      video_url?: string | null;
      trailer_url?: string | null;
      sort_order?: number;
    }>;
  }>;
  subtitle_locales?: TaxonomyLocale[];
  content_formats?: Array<{
    id?: number;
    quality: string;
    format_type: AdminContentFormat["format_type"];
    bunny_library_id: string;
    bunny_video_id: string;
    stream_url?: string | null;
    token_path?: string | null;
    drm_policy?: string | null;
    is_active?: boolean;
    is_default?: boolean;
    sort_order?: number;
    meta?: Record<string, unknown>;
  }>;
  rights_windows?: Array<{
    id?: number;
    content_format_quality?: string | null;
    country_code?: string | null;
    country_codes?: string[];
    is_allowed?: boolean;
    starts_at?: string | null;
    ends_at?: string | null;
    meta?: Record<string, unknown>;
  }>;
  subtitle_tracks?: Array<{
    id?: number;
    content_format_quality?: string | null;
    locale: TaxonomyLocale;
    label: string;
    file_url: string;
    is_default?: boolean;
    sort_order?: number;
  }>;
  premiere_events?: Array<{
    id?: number;
    title: string;
    starts_at: string;
    ends_at?: string | null;
    is_active?: boolean;
    is_public?: boolean;
    meta?: Record<string, unknown>;
  }>;
  creator_ids?: number[];
  available_qualities: string[];
  is_free: boolean;
  price_amount?: number | null;
  currency?: string;
  rental_days?: number | null;
  sort_order?: number;
  canonical_url?: string | null;
  taxonomy_ids?: number[];
}

export interface AuditLogItem {
  id: number;
  timestamp: string | null;
  user: string;
  user_id: number | null;
  action: string;
  target: string;
  details: string;
  entity_type: string;
  entity_id: string | null;
  ip_address: string | null;
  payload: Record<string, unknown>;
}

export interface AuditLogsResponse {
  items: AuditLogItem[];
}

export type PricePlanOfferType = "rental" | "lifetime";

export interface PricePlanItem {
  offer_type: PricePlanOfferType;
  quality: string;
  price_amount: number;
  rental_days: number | null;
  /** Set instead of rental_days for a rental sold by the hour. */
  rental_hours?: number | null;
}

export interface PricePlan {
  id: number;
  /** Internal, admin only (e.g. "Plus Moldova"). */
  name: string;
  /** Shown on the website and apps (e.g. "Plus"). */
  display_name: string;
  /** Hex colour of the plan's price cards on the website, e.g. "#E50914". */
  color: string | null;
  description: string | null;
  currency: string;
  sort_order: number;
  items: PricePlanItem[];
  offers_count: number;
  contents_count: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface PricePlanPayload {
  name: string;
  display_name?: string | null;
  color?: string | null;
  description?: string | null;
  currency?: string;
  sort_order?: number;
  items: PricePlanItem[];
}

export interface PricePlanIndexResponse {
  items: PricePlan[];
  options: {
    offer_types: Array<{ value: PricePlanOfferType; label: string }>;
    qualities: string[];
  };
}

export interface PricePlanOfferChange {
  offer_id: number;
  content_id: number;
  content_title: string | null;
  offer_type: AdminOfferType;
  quality: string;
  price_amount: number;
  rental_days: number | null;
  rental_hours?: number | null;
  currency: string;
  new_price_amount?: number;
  new_rental_days?: number | null;
  new_rental_hours?: number | null;
  new_currency?: string;
}

export interface PricePlanPreview {
  updated: PricePlanOfferChange[];
  detached: PricePlanOfferChange[];
  unchanged_count: number;
  contents_count: number;
}

export interface PricePlanSaveResult {
  updated_offers: number;
  detached_offers: number;
  created_offers: number;
  affected_contents: number;
}

export interface PricePlanApplyResult {
  content_id: number;
  content_title: string;
  linked: number;
  created: number;
  updated: number;
  deactivated: number;
  skipped_qualities: string[];
  conflicts: string[];
  manual_hidden: boolean;
}

export interface PricePlanContent {
  id: number;
  title: string;
  slug: string;
  type: string;
  poster_url: string | null;
  live_offers: number;
}
