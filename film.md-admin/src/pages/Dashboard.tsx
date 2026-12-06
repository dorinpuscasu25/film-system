import React from "react";
import {
  BarChart3Icon,
  ChevronDownIcon,
  Clock3Icon,
  DollarSignIcon,
  EyeIcon,
  FilmIcon,
  FilterIcon,
  Globe2Icon,
  RotateCcwIcon,
  ShoppingCartIcon,
  UsersIcon,
} from "lucide-react";
import { Tabs } from "../components/shared/Tabs";
import { Button } from "../components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "../components/ui/card";
import { Input } from "../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../components/ui/table";
import { useAdmin } from "../hooks/useAdmin";
import { adminApi } from "../lib/api";
import {
  AnalyticsContentPerformance,
  AnalyticsFilters,
  AnalyticsResponse,
  AnalyticsTimelinePoint,
} from "../types";

type DashboardTab = "overview" | "content" | "audience";
type TimelineMetric = "revenue" | "sales" | "views" | "sessions";

const SELECT_CLASS =
  "h-10 w-full rounded-md border border-input bg-background px-3 text-sm text-foreground shadow-sm focus:outline-none focus:ring-2 focus:ring-ring";

function localDate(daysAgo = 0) {
  const date = new Date();
  date.setDate(date.getDate() - daysAgo);
  return date.toISOString().slice(0, 10);
}

function defaultFilters(): AnalyticsFilters {
  return {
    from: localDate(29),
    to: localDate(),
    group_by: "day",
  };
}

function formatCurrency(amount: number, currency = "MDL") {
  return new Intl.NumberFormat("ro-MD", {
    style: "currency",
    currency,
    maximumFractionDigits: 2,
  }).format(Number.isFinite(amount) ? amount : 0);
}

function formatNumber(value: number) {
  return new Intl.NumberFormat("ro-MD").format(Number.isFinite(value) ? value : 0);
}

function formatDuration(seconds: number) {
  const normalized = Math.max(0, Number.isFinite(seconds) ? seconds : 0);
  const hours = Math.floor(normalized / 3600);
  const minutes = Math.floor((normalized % 3600) / 60);

  return hours > 0 ? `${formatNumber(hours)}h ${minutes}m` : `${minutes}m`;
}

function countryFlag(code: string) {
  if (!/^[A-Z]{2}$/.test(code)) {
    return "🌐";
  }

  return String.fromCodePoint(...code.split("").map((letter) => 127397 + letter.charCodeAt(0)));
}

function quickRange(days: number): AnalyticsFilters {
  return {
    from: localDate(days - 1),
    to: localDate(),
    group_by: days > 62 ? "month" : "day",
  };
}

export function Dashboard() {
  const { navigate, can, currentUser } = useAdmin();
  const [activeTab, setActiveTab] = React.useState<DashboardTab>("overview");
  const [draftFilters, setDraftFilters] = React.useState<AnalyticsFilters>(defaultFilters);
  const [appliedFilters, setAppliedFilters] = React.useState<AnalyticsFilters>(defaultFilters);
  const [analytics, setAnalytics] = React.useState<AnalyticsResponse | null>(null);
  const [isLoading, setIsLoading] = React.useState(true);
  const [error, setError] = React.useState<string | null>(null);

  React.useEffect(() => {
    let cancelled = false;
    setIsLoading(true);
    setError(null);

    adminApi
      .getAnalytics(appliedFilters)
      .then((response) => {
        if (!cancelled) {
          setAnalytics(response);
        }
      })
      .catch((requestError) => {
        if (!cancelled) {
          setError(requestError instanceof Error ? requestError.message : "Statisticile nu au putut fi încărcate.");
        }
      })
      .finally(() => {
        if (!cancelled) {
          setIsLoading(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [appliedFilters]);

  const applyQuickRange = (days: number) => {
    const next = { ...draftFilters, ...quickRange(days) };
    setDraftFilters(next);
    setAppliedFilters(next);
  };

  const resetFilters = () => {
    const next = defaultFilters();
    setDraftFilters(next);
    setAppliedFilters(next);
  };

  const options = analytics?.filters.options;
  const currency = analytics?.currency ?? "MDL";
  const isScoped = analytics?.scope.is_content_scoped ?? currentUser?.content_scope_assigned ?? false;

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
        <div className="page-header">
          <h1 className="page-title">Statistici</h1>
          <p className="page-description">
            Vânzări, vizionări, audiență și venituri analizate separat, pentru perioada și conținutul ales.
          </p>
          {isScoped ? (
            <p className="mt-2 inline-flex rounded-full border border-sky-500/30 bg-sky-500/10 px-3 py-1 text-xs font-medium text-sky-700 dark:text-sky-300">
              Vezi exclusiv datele filmelor care ți-au fost atribuite.
            </p>
          ) : null}
        </div>

        {can("commerce.view_billing") ? (
          <Button variant="outline" className="w-full sm:w-auto" onClick={() => navigate("billing", null, ["Facturare"])}>
            <DollarSignIcon className="h-4 w-4" />
            Deschide finanțele
          </Button>
        ) : null}
      </div>

      <Tabs
        tabs={[
          { id: "overview", label: "Prezentare generală", icon: BarChart3Icon },
          { id: "content", label: "Performanță filme", icon: FilmIcon },
          { id: "audience", label: "Audiență și țări", icon: Globe2Icon },
        ]}
        activeTab={activeTab}
        onChange={(value) => setActiveTab(value as DashboardTab)}
      />

      <AnalyticsFiltersCard
        filters={draftFilters}
        options={options}
        loading={isLoading}
        onChange={setDraftFilters}
        onApply={() => setAppliedFilters({ ...draftFilters })}
        onReset={resetFilters}
        onQuickRange={applyQuickRange}
      />

      {error ? (
        <div className="rounded-lg border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">
          {error}
        </div>
      ) : null}

      {activeTab === "overview" ? (
        <OverviewTab analytics={analytics} loading={isLoading} currency={currency} />
      ) : null}

      {activeTab === "content" ? (
        <ContentPerformanceTab analytics={analytics} loading={isLoading} currency={currency} />
      ) : null}

      {activeTab === "audience" ? (
        <AudienceTab analytics={analytics} loading={isLoading} currency={currency} />
      ) : null}
    </div>
  );
}

function AnalyticsFiltersCard({
  filters,
  options,
  loading,
  onChange,
  onApply,
  onReset,
  onQuickRange,
}: {
  filters: AnalyticsFilters;
  options: AnalyticsResponse["filters"]["options"] | undefined;
  loading: boolean;
  onChange: React.Dispatch<React.SetStateAction<AnalyticsFilters>>;
  onApply: () => void;
  onReset: () => void;
  onQuickRange: (days: number) => void;
}) {
  // On a phone the seven filters would push every number below the fold: they fold away
  // behind a toggle there, while the quick ranges stay one tap away.
  const [expanded, setExpanded] = React.useState(false);
  const activeCount = [filters.content_id, filters.genre_id, filters.country_code, filters.administrative_area].filter(Boolean).length;

  return (
    <Card>
      <CardHeader className="p-4 pb-4 sm:p-6 sm:pb-4">
        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
          <div>
            <CardTitle className="flex items-center gap-2 text-lg">
              <FilterIcon className="h-4 w-4" />
              Filtre analiză
            </CardTitle>
            <CardDescription className="hidden sm:block">
              Toți indicatorii și toate taburile folosesc simultan filtrele de mai jos.
            </CardDescription>
            <CardDescription className="sm:hidden">
              {filters.from ?? "…"} — {filters.to ?? "…"}
              {activeCount > 0 ? ` · ${activeCount} ${activeCount === 1 ? "filtru activ" : "filtre active"}` : ""}
            </CardDescription>
          </div>
          <div className="grid grid-cols-3 gap-2 sm:flex sm:flex-wrap">
            <Button size="sm" variant="outline" onClick={() => onQuickRange(7)}>
              7 zile
            </Button>
            <Button size="sm" variant="outline" onClick={() => onQuickRange(30)}>
              30 zile
            </Button>
            <Button size="sm" variant="outline" onClick={() => onQuickRange(90)}>
              3 luni
            </Button>
          </div>
        </div>
        <Button
          type="button"
          variant="ghost"
          size="sm"
          className="mt-2 w-full justify-between md:hidden"
          aria-expanded={expanded}
          onClick={() => setExpanded((value) => !value)}
        >
          {expanded ? "Ascunde filtrele" : "Toate filtrele"}
          <ChevronDownIcon className={`h-4 w-4 transition-transform ${expanded ? "rotate-180" : ""}`} />
        </Button>
      </CardHeader>
      <CardContent className={`space-y-4 p-4 pt-0 sm:p-6 sm:pt-0 ${expanded ? "" : "hidden md:block"}`}>
        <div className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
          <FilterField label="De la">
            <Input
              type="date"
              value={filters.from ?? ""}
              onChange={(event) => onChange((current) => ({ ...current, from: event.target.value }))}
            />
          </FilterField>
          <FilterField label="Până la">
            <Input
              type="date"
              value={filters.to ?? ""}
              onChange={(event) => onChange((current) => ({ ...current, to: event.target.value }))}
            />
          </FilterField>
          <FilterField label="Film">
            <select
              className={SELECT_CLASS}
              value={filters.content_id ?? ""}
              onChange={(event) =>
                onChange((current) => ({
                  ...current,
                  content_id: event.target.value ? Number(event.target.value) : null,
                }))
              }
            >
              <option value="">Toate filmele</option>
              {(options?.contents ?? []).map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </FilterField>
          <FilterField label="Gen">
            <select
              className={SELECT_CLASS}
              value={filters.genre_id ?? ""}
              onChange={(event) =>
                onChange((current) => ({
                  ...current,
                  genre_id: event.target.value ? Number(event.target.value) : null,
                }))
              }
            >
              <option value="">Toate genurile</option>
              {(options?.genres ?? []).map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </FilterField>
          <FilterField label="Țară">
            <select
              className={SELECT_CLASS}
              value={filters.country_code ?? ""}
              onChange={(event) => onChange((current) => ({ ...current, country_code: event.target.value }))}
            >
              <option value="">Toate țările</option>
              {(options?.countries ?? []).map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </FilterField>
          <FilterField label="Regiune de facturare">
            <select
              className={SELECT_CLASS}
              value={filters.administrative_area ?? ""}
              onChange={(event) =>
                onChange((current) => ({ ...current, administrative_area: event.target.value }))
              }
            >
              <option value="">Toate regiunile</option>
              {(options?.regions ?? []).map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </FilterField>
          <FilterField label="Grupare grafic">
            <select
              className={SELECT_CLASS}
              value={filters.group_by ?? "day"}
              onChange={(event) =>
                onChange((current) => ({ ...current, group_by: event.target.value as "day" | "month" }))
              }
            >
              <option value="day">Pe zile</option>
              <option value="month">Pe luni</option>
            </select>
          </FilterField>
        </div>

        <div className="grid grid-cols-2 gap-2 border-t pt-4 sm:flex sm:flex-wrap sm:justify-end">
          <Button variant="ghost" onClick={onReset}>
            <RotateCcwIcon className="h-4 w-4" />
            Resetează
          </Button>
          <Button
            onClick={() => {
              onApply();
              setExpanded(false);
            }}
            disabled={loading}
          >
            <FilterIcon className="h-4 w-4" />
            {loading ? "Se aplică..." : "Aplică filtrele"}
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}

function FilterField({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <label className="block min-w-0 space-y-2 text-sm">
      <span className="block truncate font-medium text-muted-foreground">{label}</span>
      {children}
    </label>
  );
}

function OverviewTab({
  analytics,
  loading,
  currency,
}: {
  analytics: AnalyticsResponse | null;
  loading: boolean;
  currency: string;
}) {
  const stats = analytics?.stats;

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
        <MetricCard
          label="Venit din vânzări"
          value={formatCurrency(stats?.revenue_amount ?? 0, currency)}
          detail={`${formatNumber(stats?.sales_count ?? 0)} vânzări plătite`}
          icon={DollarSignIcon}
          tone="positive"
        />
        <MetricCard
          label="Vizionări"
          value={formatNumber(stats?.views_count ?? 0)}
          detail={`${formatNumber(stats?.sessions_count ?? 0)} sesiuni pornite`}
          icon={EyeIcon}
          tone="info"
        />
        <MetricCard
          label="Timp vizionat"
          value={formatDuration(stats?.watch_time_seconds ?? 0)}
          detail={`${formatNumber(stats?.unique_viewers_count ?? 0)} spectatori unici`}
          icon={Clock3Icon}
          tone="warning"
        />
        <MetricCard
          label="Comenzi"
          value={formatNumber(stats?.orders_count ?? 0)}
          detail={`${formatNumber(stats?.free_claims_count ?? 0)} accesări gratuite`}
          icon={ShoppingCartIcon}
          tone="neutral"
        />
      </div>

      <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
        <Card>
          <CardHeader>
            <CardTitle>Evoluție în timp</CardTitle>
            <CardDescription>
              {analytics
                ? `${analytics.range.from} — ${analytics.range.to}, grupare pe ${
                    analytics.range.group_by === "month" ? "luni" : "zile"
                  }.`
                : "Venituri, vânzări și consum pentru intervalul selectat."}
            </CardDescription>
          </CardHeader>
          <CardContent>
            <PerformanceTimeline
              points={analytics?.timeline ?? []}
              currency={currency}
              loading={loading}
            />
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Top filme</CardTitle>
            <CardDescription>Clasare după venit, apoi după vizionări.</CardDescription>
          </CardHeader>
          <CardContent className="space-y-3">
            {(analytics?.content_performance ?? []).slice(0, 5).map((content, index) => (
              <div key={content.content_id} className="rounded-lg border bg-background p-4">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="truncate font-medium">{content.title}</p>
                    <p className="text-xs text-muted-foreground">{content.genres.join(", ") || "Fără gen"}</p>
                  </div>
                  <span className="rounded-full bg-muted px-2 py-1 text-xs font-semibold">#{index + 1}</span>
                </div>
                <div className="mt-3 grid grid-cols-2 gap-2 text-sm">
                  <div>
                    <p className="text-xs text-muted-foreground">Venit</p>
                    <p className="font-semibold text-emerald-600">
                      +{formatCurrency(content.revenue_amount, currency)}
                    </p>
                  </div>
                  <div>
                    <p className="text-xs text-muted-foreground">Vizionări</p>
                    <p className="font-semibold text-sky-600">{formatNumber(content.views_count)}</p>
                  </div>
                </div>
              </div>
            ))}
            {!loading && (analytics?.content_performance.length ?? 0) === 0 ? (
              <EmptyState label="Nu există date pentru filtrele selectate." />
            ) : null}
          </CardContent>
        </Card>
      </div>
    </div>
  );
}

function ContentPerformanceTab({
  analytics,
  loading,
  currency,
}: {
  analytics: AnalyticsResponse | null;
  loading: boolean;
  currency: string;
}) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>Performanță pe film</CardTitle>
        <CardDescription>
          Compară direct câte vânzări, vizionări și minute de consum a produs fiecare titlu.
        </CardDescription>
      </CardHeader>
      <CardContent className="p-0">
        <ul className="divide-y border-t md:hidden">
          {(analytics?.content_performance ?? []).map((content) => (
            <li key={content.content_id} className="px-4 py-3">
              <p className="font-medium leading-snug">{content.title}</p>
              <p className="text-xs text-muted-foreground">
                {content.genres.join(", ") || "Fără gen"} · {content.type}
              </p>
              <dl className="mt-2 grid grid-cols-3 gap-x-3 gap-y-2 text-sm">
                <MobileStat label="Venit" value={`+${formatCurrency(content.revenue_amount, currency)}`} className="font-semibold text-emerald-600" />
                <MobileStat label="Vânzări" value={formatNumber(content.sales_count)} />
                <MobileStat label="Vizionări" value={formatNumber(content.views_count)} className="font-medium text-sky-600" />
                <MobileStat label="Spectatori" value={formatNumber(content.unique_viewers_count)} />
                <MobileStat label="Timp vizionat" value={formatDuration(content.watch_time_seconds)} />
                <MobileStat label="Sesiuni" value={formatNumber(content.sessions_count)} />
              </dl>
            </li>
          ))}
          {(analytics?.content_performance.length ?? 0) === 0 ? (
            <li className="px-4 py-12 text-center text-sm text-muted-foreground">
              {loading ? "Se încarcă performanța filmelor..." : "Nu există rezultate pentru filtrele curente."}
            </li>
          ) : null}
        </ul>
        <div className="hidden overflow-x-auto md:block">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Film</TableHead>
                <TableHead className="text-right">Vânzări</TableHead>
                <TableHead className="text-right">Venit</TableHead>
                <TableHead className="text-right">Vizionări</TableHead>
                <TableHead className="text-right">Sesiuni</TableHead>
                <TableHead className="text-right">Spectatori</TableHead>
                <TableHead className="text-right">Timp vizionat</TableHead>
                <TableHead className="text-right">Trafic</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {(analytics?.content_performance ?? []).map((content) => (
                <ContentPerformanceRow key={content.content_id} content={content} currency={currency} />
              ))}
              {(analytics?.content_performance.length ?? 0) === 0 ? (
                <TableRow>
                  <TableCell colSpan={8} className="h-32 text-center text-muted-foreground">
                    {loading ? "Se încarcă performanța filmelor..." : "Nu există rezultate pentru filtrele curente."}
                  </TableCell>
                </TableRow>
              ) : null}
            </TableBody>
          </Table>
        </div>
      </CardContent>
    </Card>
  );
}

function ContentPerformanceRow({
  content,
  currency,
}: {
  content: AnalyticsContentPerformance;
  currency: string;
}) {
  return (
    <TableRow>
      <TableCell>
        <div className="max-w-[280px]">
          <p className="truncate font-medium">{content.title}</p>
          <p className="truncate text-xs text-muted-foreground">
            {content.genres.join(", ") || "Fără gen"} · {content.type}
          </p>
        </div>
      </TableCell>
      <TableCell className="text-right font-medium">{formatNumber(content.sales_count)}</TableCell>
      <TableCell className="text-right font-semibold text-emerald-600">
        +{formatCurrency(content.revenue_amount, currency)}
      </TableCell>
      <TableCell className="text-right font-medium text-sky-600">{formatNumber(content.views_count)}</TableCell>
      <TableCell className="text-right">{formatNumber(content.sessions_count)}</TableCell>
      <TableCell className="text-right">{formatNumber(content.unique_viewers_count)}</TableCell>
      <TableCell className="text-right">{formatDuration(content.watch_time_seconds)}</TableCell>
      <TableCell className="text-right">{content.bandwidth_gb.toFixed(2)} GB</TableCell>
    </TableRow>
  );
}

function AudienceTab({
  analytics,
  loading,
  currency,
}: {
  analytics: AnalyticsResponse | null;
  loading: boolean;
  currency: string;
}) {
  const countries = analytics?.country_breakdown ?? [];
  const totalViews = Math.max(1, countries.reduce((sum, row) => sum + row.views_count, 0));

  return (
    <div className="space-y-6">
      <div className="grid gap-3 sm:gap-4 md:grid-cols-3">
        <MetricCard
          label="Țări active"
          value={formatNumber(countries.length)}
          detail="Cu vizionări sau cumpărări în interval"
          icon={Globe2Icon}
          tone="info"
        />
        <MetricCard
          label="Spectatori unici"
          value={formatNumber(analytics?.stats.unique_viewers_count ?? 0)}
          detail={`${formatNumber(analytics?.stats.sessions_count ?? 0)} sesiuni`}
          icon={UsersIcon}
          tone="neutral"
        />
        <MetricCard
          label="Trafic video"
          value={`${(analytics?.stats.bandwidth_gb ?? 0).toFixed(2)} GB`}
          detail={formatDuration(analytics?.stats.watch_time_seconds ?? 0)}
          icon={EyeIcon}
          tone="warning"
        />
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Distribuție geografică</CardTitle>
          <CardDescription>
            Vizionările folosesc țara sesiunii video; venitul folosește țara din adresa de facturare.
          </CardDescription>
        </CardHeader>
        <CardContent className="p-0">
          <ul className="divide-y border-t md:hidden">
            {countries.map((country) => {
              const share = (country.views_count / totalViews) * 100;

              return (
                <li key={country.country_code} className="px-4 py-3">
                  <div className="flex items-center justify-between gap-3">
                    <p className="font-medium">
                      <span className="mr-2 text-lg">{countryFlag(country.country_code)}</span>
                      {country.country_code}
                    </p>
                    <p className="text-sm font-semibold text-emerald-600">
                      +{formatCurrency(country.revenue_amount, currency)}
                    </p>
                  </div>
                  <div className="mt-2 h-2 overflow-hidden rounded-full bg-muted">
                    <div className="h-full rounded-full bg-sky-500" style={{ width: `${Math.min(100, share)}%` }} />
                  </div>
                  <dl className="mt-2 grid grid-cols-3 gap-3 text-sm">
                    <MobileStat label="Vizionări" value={`${formatNumber(country.views_count)} · ${share.toFixed(1)}%`} className="font-medium text-sky-600" />
                    <MobileStat label="Timp vizionat" value={formatDuration(country.watch_time_seconds)} />
                    <MobileStat label="Vânzări" value={formatNumber(country.sales_count)} />
                  </dl>
                </li>
              );
            })}
            {countries.length === 0 ? (
              <li className="px-4 py-12 text-center text-sm text-muted-foreground">
                {loading ? "Se încarcă audiența..." : "Nu există date geografice pentru filtrele curente."}
              </li>
            ) : null}
          </ul>
          <div className="hidden overflow-x-auto md:block">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Țară</TableHead>
                  <TableHead className="text-right">Vizionări</TableHead>
                  <TableHead className="text-right">Pondere</TableHead>
                  <TableHead className="text-right">Timp vizionat</TableHead>
                  <TableHead className="text-right">Vânzări</TableHead>
                  <TableHead className="text-right">Venit</TableHead>
                  <TableHead className="w-[24%]">Distribuție</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {countries.map((country) => {
                  const share = (country.views_count / totalViews) * 100;

                  return (
                    <TableRow key={country.country_code}>
                      <TableCell>
                        <span className="mr-2 text-lg">{countryFlag(country.country_code)}</span>
                        <span className="font-medium">{country.country_code}</span>
                      </TableCell>
                      <TableCell className="text-right font-medium text-sky-600">
                        {formatNumber(country.views_count)}
                      </TableCell>
                      <TableCell className="text-right">{share.toFixed(1)}%</TableCell>
                      <TableCell className="text-right">{formatDuration(country.watch_time_seconds)}</TableCell>
                      <TableCell className="text-right">{formatNumber(country.sales_count)}</TableCell>
                      <TableCell className="text-right font-semibold text-emerald-600">
                        +{formatCurrency(country.revenue_amount, currency)}
                      </TableCell>
                      <TableCell>
                        <div className="h-2 overflow-hidden rounded-full bg-muted">
                          <div
                            className="h-full rounded-full bg-sky-500"
                            style={{ width: `${Math.min(100, share)}%` }}
                          />
                        </div>
                      </TableCell>
                    </TableRow>
                  );
                })}
                {countries.length === 0 ? (
                  <TableRow>
                    <TableCell colSpan={7} className="h-32 text-center text-muted-foreground">
                      {loading ? "Se încarcă audiența..." : "Nu există date geografice pentru filtrele curente."}
                    </TableCell>
                  </TableRow>
                ) : null}
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>
    </div>
  );
}

function MobileStat({ label, value, className = "" }: { label: string; value: string; className?: string }) {
  return (
    <div className="min-w-0">
      <dt className="truncate text-[11px] text-muted-foreground">{label}</dt>
      <dd className={`truncate tabular-nums ${className}`}>{value}</dd>
    </div>
  );
}

function MetricCard({
  label,
  value,
  detail,
  icon: Icon,
  tone,
}: {
  label: string;
  value: string;
  detail: string;
  icon: React.ElementType;
  tone: "positive" | "info" | "warning" | "neutral";
}) {
  const classes = {
    positive: "border-emerald-500/30 bg-emerald-500/5 text-emerald-600 dark:text-emerald-400",
    info: "border-sky-500/30 bg-sky-500/5 text-sky-600 dark:text-sky-400",
    warning: "border-amber-500/30 bg-amber-500/5 text-amber-600 dark:text-amber-400",
    neutral: "border-border bg-card text-foreground",
  }[tone];

  return (
    <Card className={classes}>
      <CardHeader className="flex flex-row items-start justify-between gap-2 space-y-0 p-3 pb-1 sm:p-6 sm:pb-2">
        <div className="min-w-0">
          <CardDescription className="text-xs sm:text-sm">{label}</CardDescription>
          <CardTitle className="mt-1 break-words text-lg tabular-nums sm:mt-2 sm:text-2xl">{value}</CardTitle>
        </div>
        <div className="hidden rounded-lg border border-current/20 bg-background/70 p-2 min-[420px]:block">
          <Icon className="h-5 w-5" />
        </div>
      </CardHeader>
      <CardContent className="p-3 pt-0 sm:p-6 sm:pt-0">
        <p className="text-xs text-muted-foreground">{detail}</p>
      </CardContent>
    </Card>
  );
}

function PerformanceTimeline({
  points,
  currency,
  loading,
}: {
  points: AnalyticsTimelinePoint[];
  currency: string;
  loading: boolean;
}) {
  const [metric, setMetric] = React.useState<TimelineMetric>("revenue");
  const valueFor = (point: AnalyticsTimelinePoint) => {
    if (metric === "revenue") return point.revenue_amount;
    if (metric === "sales") return point.sales_count;
    if (metric === "views") return point.views_count;
    return point.sessions_count;
  };
  const maxValue = Math.max(1, ...points.map(valueFor));
  const minWidth = Math.max(600, points.length * 34);
  // Phones have no hover: a tapped column is described above the chart instead, and the
  // axis shows only the first, middle and last date so it stays legible at 375px.
  const [selectedPeriod, setSelectedPeriod] = React.useState<string | null>(null);
  const axisLabels = Array.from(new Set([0, Math.floor((points.length - 1) / 2), points.length - 1]))
    .map((index) => points[index])
    .filter(Boolean);
  const selectedPoint = points.find((point) => point.period === selectedPeriod) ?? null;
  const format = (value: number) =>
    metric === "revenue" ? formatCurrency(value, currency) : formatNumber(value);
  const total = points.reduce((sum, point) => sum + valueFor(point), 0);

  if (points.length === 0) {
    return <EmptyState label={loading ? "Se încarcă evoluția..." : "Nu există date pentru intervalul selectat."} />;
  }

  return (
    <div className="space-y-5">
      <Tabs
        tabs={[
          { id: "revenue", label: "Venit" },
          { id: "sales", label: "Vânzări" },
          { id: "views", label: "Vizionări" },
          { id: "sessions", label: "Sesiuni" },
        ]}
        activeTab={metric}
        onChange={(value) => setMetric(value as TimelineMetric)}
      />

      <div className="flex items-baseline justify-between gap-3 rounded-lg bg-muted/40 px-3 py-2 text-sm lg:hidden" aria-live="polite">
        <span className="text-muted-foreground">{selectedPoint ? selectedPoint.label : "Total perioadă"}</span>
        <span className="font-semibold tabular-nums">{format(selectedPoint ? valueFor(selectedPoint) : total)}</span>
      </div>

      <div className="overflow-hidden pb-2 lg:overflow-x-auto">
        <div
          className="grid h-56 items-end gap-0.5 [grid-template-columns:repeat(var(--chart-points),minmax(0,1fr))] sm:h-72 sm:gap-1 lg:h-72 lg:min-w-[var(--chart-min-width)] lg:gap-2 lg:[grid-template-columns:repeat(var(--chart-points),minmax(22px,1fr))]"
          style={
            {
              "--chart-points": points.length,
              "--chart-min-width": `${minWidth}px`,
            } as React.CSSProperties
          }
        >
          {points.map((point) => {
            const value = valueFor(point);
            const height = Math.max(2, (value / maxValue) * 100);
            const isSelected = point.period === selectedPeriod;

            return (
              <button
                type="button"
                key={point.period}
                className="group flex h-full min-w-0 cursor-default flex-col justify-end gap-2 lg:cursor-auto"
                onClick={() => setSelectedPeriod(isSelected ? null : point.period)}
                aria-label={`${point.label}: ${format(value)}`}
                aria-pressed={isSelected}
              >
                <div className="invisible hidden rounded-md border bg-popover px-2 py-1 text-center text-[11px] shadow-sm group-hover:visible lg:block">
                  <p className="font-semibold">{format(value)}</p>
                  <p className="text-muted-foreground">{point.label}</p>
                </div>
                <div className="flex w-full flex-1 items-end">
                  <div
                    className={`w-full rounded-t-sm ${
                      metric === "revenue"
                        ? "bg-emerald-500"
                        : metric === "views"
                          ? "bg-sky-500"
                          : metric === "sales"
                            ? "bg-violet-500"
                            : "bg-amber-500"
                    } ${selectedPeriod && !isSelected ? "max-lg:opacity-40" : ""}`}
                    style={{ height: `${height}%` }}
                  />
                </div>
                <p className="hidden w-full truncate text-center text-[10px] text-muted-foreground lg:block">
                  {point.label}
                </p>
              </button>
            );
          })}
        </div>
        <div className="mt-2 flex justify-between gap-2 text-[10px] text-muted-foreground lg:hidden" aria-hidden="true">
          {axisLabels.map((point) => (
            <span key={point.period}>{point.label}</span>
          ))}
        </div>
      </div>
    </div>
  );
}

function EmptyState({ label }: { label: string }) {
  return (
    <div className="flex h-48 items-center justify-center rounded-lg border border-dashed text-sm text-muted-foreground">
      {label}
    </div>
  );
}
