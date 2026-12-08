import { useTranslation } from "react-i18next";
import { useEffect, useState } from "react";
import {
  ChevronLeftIcon,
  ChevronRightIcon,
  CreditCardIcon,
  DollarSignIcon,
  ChartNoAxesCombinedIcon,
  FilmIcon,
  GlobeIcon,
  HomeIcon,
  KeyIcon,
  LayersIcon,
  MegaphoneIcon,
  MessageSquareTextIcon,
  PlayCircleIcon,
  SettingsIcon,
  TagsIcon,
  TicketIcon,
  UserCircleIcon,
  UsersIcon,
  Video as VideoIcon,
  XIcon,
  type LucideIcon,
} from "lucide-react";
import { cn } from "../lib/utils";
import { useAdmin } from "../hooks/useAdmin";
import type { AdminPage } from "../hooks/useAdmin";
import { Button } from "./ui/button";
import { LanguageSwitcher } from "./LanguageSwitcher";

type MenuItem = {
  id: AdminPage;
  label: string;
  icon: LucideIcon;
  show: boolean;
};

const DESKTOP_QUERY = "(min-width: 1024px)";

function useIsDesktop() {
  const [isDesktop, setIsDesktop] = useState(() =>
    typeof window === "undefined" ? true : window.matchMedia(DESKTOP_QUERY).matches,
  );

  useEffect(() => {
    const query = window.matchMedia(DESKTOP_QUERY);
    const update = () => setIsDesktop(query.matches);
    update();
    query.addEventListener("change", update);
    return () => query.removeEventListener("change", update);
  }, []);

  return isDesktop;
}

interface SidebarProps {
  /** Below the lg breakpoint the sidebar is a drawer, shown only while this is true. */
  mobileOpen: boolean;
  onMobileClose: () => void;
}

export function Sidebar({ mobileOpen, onMobileClose }: SidebarProps) {
  const { currentPage, navigate, sidebarCollapsed: collapsedSetting, toggleSidebar, can } =
    useAdmin();
  const { t } = useTranslation();
  const isDesktop = useIsDesktop();
  // The icon-only rail is a desktop feature; the phone drawer always shows labels.
  const sidebarCollapsed = isDesktop && collapsedSetting;

  const menuGroups: Array<{ title: string; items: MenuItem[] }> = [
    {
      title: t("nav.dashboard"),
      items: [
        {
          id: "reporting",
          label: "Raportare",
          icon: ChartNoAxesCombinedIcon,
          show: can("content.view_financials"),
        },
        {
          id: "dashboard",
          label: t("nav.dashboard"),
          icon: HomeIcon,
          show: true,
        },
        {
          id: "catalog",
          label: t("nav.content"),
          icon: FilmIcon,
          show: can("content.view"),
        },
        {
          id: "reviews",
          label: "Review-uri",
          icon: MessageSquareTextIcon,
          show: can("content.view"),
        },
        // {
        //   id: "media",
        //   label: t("nav.media"),
        //   icon: ImageIcon,
        //   show: can("media.view"),
        // },
        {
          id: "taxonomies",
          label: t("nav.taxonomies"),
          icon: TagsIcon,
          show: can("taxonomies.view"),
        },
      ],
    },
    {
      title: t("nav.commerce"),
      items: [
        {
          id: "billing",
          label: t("nav.billing"),
          icon: CreditCardIcon,
          show: can("commerce.view_billing"),
        },
        {
          id: "price-settings",
          label: "Setări prețuri",
          icon: DollarSignIcon,
          show: can("commerce.view_billing"),
        },
        {
          id: "price-plans",
          label: "Planuri de preț",
          icon: LayersIcon,
          show: can("commerce.view"),
        },
        {
          id: "coupons",
          label: t("nav.coupons"),
          icon: TicketIcon,
          show: can("commerce.view"),
        },
        {
          id: "geo-stats",
          label: t("nav.geo"),
          icon: GlobeIcon,
          show: can("commerce.view_billing"),
        },
      ],
    },
    {
      title: t("nav.ads"),
      items: [
        {
          id: "ads",
          label: t("nav.ads"),
          icon: MegaphoneIcon,
          show: can("advertising.view"),
        },
        {
          id: "watch-parties",
          label: t("nav.watch_parties"),
          icon: VideoIcon,
          // Watch parties are switched off on every storefront (web and iOS); the page stays
          // in the code but is no longer reachable.
          show: false,
        },
      ],
    },
    {
      title: t("nav.users"),
      items: [
        {
          id: "users",
          label: t("nav.users"),
          icon: UsersIcon,
          show: can("users.view"),
        },
        {
          id: "content-creators",
          label: t("nav.creators"),
          icon: UserCircleIcon,
          show: can("users.view"),
        },
        {
          id: "roles",
          label: t("nav.roles"),
          icon: KeyIcon,
          show: can("settings.manage_roles") || can("users.view"),
        },
      ],
    },
    {
      title: t("nav.settings"),
      items: [
        {
          id: "settings",
          label: t("nav.settings"),
          icon: SettingsIcon,
          show:
            can("settings.view")
            || can("settings.edit_home_curation")
            || can("cms.view")
            || can("settings.manage_backups"),
        },
      ],
    },
  ];

  return (
    <>
    {mobileOpen && !isDesktop ? (
      <div
        className="fixed inset-0 z-40 bg-black/50 lg:hidden"
        aria-hidden="true"
        onClick={onMobileClose}
      />
    ) : null}
    <aside
      aria-label="Navigare principală"
      className={cn(
        "fixed inset-y-0 left-0 z-50 flex w-[min(18rem,85vw)] flex-col border-r border-sidebar-border bg-sidebar text-sidebar-foreground transition-all duration-200 lg:z-40 lg:translate-x-0",
        mobileOpen ? "translate-x-0" : "-translate-x-full",
        sidebarCollapsed ? "lg:w-16" : "lg:w-64",
      )}
    >
      <div className="border-b border-sidebar-border px-4 py-4">
        <div
          className={cn(
            "flex items-center gap-3",
            sidebarCollapsed && "justify-center lg:justify-center",
          )}
        >
          <div className="flex h-8 w-8 items-center justify-center rounded-md border border-sidebar-border bg-sidebar-accent text-sidebar-foreground">
            <PlayCircleIcon className="h-4 w-4" />
          </div>
          {!sidebarCollapsed ? (
            <div className="min-w-0 flex-1">
              <div className="text-sm font-semibold">filmoteca.md</div>
              {/*<div className="text-xs text-white/60">
                Workspace administrare
              </div>*/}
            </div>
          ) : null}
          {!isDesktop ? (
            <Button
              variant="ghost"
              size="icon"
              className="ml-auto text-white/70 hover:bg-sidebar-accent hover:text-white"
              onClick={onMobileClose}
              aria-label="Închide meniul"
            >
              <XIcon className="h-5 w-5" />
            </Button>
          ) : null}
        </div>
      </div>

      {/*<div className="px-3 py-4">
        {!sidebarCollapsed ? (
          <div className="rounded-lg border border-sidebar-border bg-sidebar-accent px-3 py-3">
            <div className="text-[11px] uppercase tracking-wide text-white/50">Echipă</div>
            <div className="mt-1 text-sm font-medium">Echipă personală</div>
          </div>
        ) : null}
      </div>*/}

      <nav className="admin-scrollbar flex-1 space-y-6 overflow-y-auto px-3 pb-4">
        {menuGroups.map((group) => {
          const visibleItems = group.items.filter((item) => item.show);
          if (visibleItems.length === 0) {
            return null;
          }

          return (
            <div key={group.title} className="space-y-1">
              {!sidebarCollapsed ? (
                <div className="px-2 py-1 text-[11px] uppercase tracking-wide text-white/40">
                  {group.title}
                </div>
              ) : null}
              {visibleItems.map((item) => {
                const Icon = item.icon;
                const isActive =
                  currentPage === item.id ||
                  (item.id === "catalog" && currentPage === "editor");

                return (
                  <button
                    key={item.id}
                    onClick={() => {
                      navigate(item.id, null, [item.label]);
                      onMobileClose();
                    }}
                    className={cn(
                      "flex w-full items-center gap-3 rounded-md px-3 py-2.5 text-sm transition-colors lg:py-2",
                      isActive
                        ? "bg-sidebar-accent text-sidebar-accent-foreground"
                        : "text-white/70 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground",
                      sidebarCollapsed && "justify-center px-2",
                    )}
                    title={sidebarCollapsed ? item.label : undefined}
                  >
                    <Icon className="h-4 w-4 shrink-0" />
                    {!sidebarCollapsed ? <span>{item.label}</span> : null}
                  </button>
                );
              })}
            </div>
          );
        })}
      </nav>

      <div className="border-t border-sidebar-border p-3 space-y-2">
        {!sidebarCollapsed ? (
          <div className="flex items-center justify-between gap-2">
            <span className="text-xs text-white/50">
              {t("common.language")}
            </span>
            <LanguageSwitcher />
          </div>
        ) : null}
        <Button
          variant="ghost"
          className="hidden w-full justify-start border border-sidebar-border text-white/70 hover:bg-sidebar-accent hover:text-white lg:inline-flex"
          onClick={toggleSidebar}
        >
          {sidebarCollapsed ? (
            <ChevronRightIcon className="h-4 w-4" />
          ) : (
            <ChevronLeftIcon className="h-4 w-4" />
          )}
          {!sidebarCollapsed ? <span>Restrânge</span> : null}
        </Button>
      </div>
    </aside>
    </>
  );
}
