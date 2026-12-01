import { ReactNode, createContext, useContext, useEffect, useLayoutEffect, useState } from 'react';
import { useLocation, useNavigate as useRouterNavigate } from 'react-router-dom';
import { adminApi, isLoginChallenge, LoginChallenge, LoginResult, setAccessTokenGetter } from '../lib/api';
import { AdminUser } from '../types';

const ACCESS_TOKEN_STORAGE_KEY = 'film_admin_access_token';

export type AdminPage =
  | 'dashboard'
  | 'catalog'
  | 'editor'
  | 'reviews'
  | 'media'
  | 'taxonomies'
  | 'collections'
  | 'billing'
  | 'reporting'
  | 'price-settings'
  | 'price-plans'
  | 'coupons'
  | 'geo-stats'
  | 'ads'
  | 'watch-parties'
  | 'content-creators'
  | 'settings'
  | 'home-curation'
  | 'seo'
  | 'discovery'
  | 'cms'
  | 'cms-settings'
  | 'menus'
  | 'playback'
  | 'users'
  | 'roles'
  | 'moderation'
  | 'bunny-health'
  | 'backups'
  | 'account';

export function adminPathForPage(page: AdminPage, contentId: string | null = null): string {
  if (page === 'editor') {
    return contentId && contentId !== 'new' ? `/movies/${contentId}` : '/movies/new';
  }

  const paths: Record<Exclude<AdminPage, 'editor'>, string> = {
    dashboard: '/dashboard',
    catalog: '/movies',
    reviews: '/reviews',
    media: '/media',
    taxonomies: '/taxonomies',
    collections: '/collections',
    billing: '/billing',
    reporting: '/reporting',
    'price-settings': '/prices',
    'price-plans': '/price-plans',
    coupons: '/coupons',
    'geo-stats': '/geo-stats',
    ads: '/ads',
    'watch-parties': '/watch-parties',
    'content-creators': '/creators',
    settings: '/settings',
    'home-curation': '/home-curation',
    seo: '/seo',
    discovery: '/discovery',
    cms: '/cms',
    'cms-settings': '/cms/settings',
    menus: '/menus',
    playback: '/playback',
    users: '/users',
    roles: '/roles',
    moderation: '/moderation',
    'bunny-health': '/bunny-health',
    backups: '/backups',
    account: '/account',
  };

  return paths[page];
}

function defaultBreadcrumb(page: AdminPage): string[] {
  const labels: Record<AdminPage, string> = {
    dashboard: 'Tablou de bord',
    catalog: 'Filme',
    editor: 'Filme',
    reviews: 'Review-uri',
    media: 'Bibliotecă media',
    taxonomies: 'Taxonomii',
    collections: 'Colecții',
    billing: 'Costuri & venituri',
    reporting: 'Raportare',
    'price-settings': 'Setări prețuri',
    'price-plans': 'Planuri de preț',
    coupons: 'Cupoane',
    'geo-stats': 'Distribuție geografică',
    ads: 'Reclame',
    'watch-parties': 'Watch Parties',
    'content-creators': 'Titulari',
    settings: 'Setări',
    'home-curation': 'Pagina principală',
    seo: 'SEO',
    discovery: 'Căutare',
    cms: 'Pagini',
    'cms-settings': 'Setări',
    menus: 'Meniuri',
    playback: 'Playback',
    users: 'Utilizatori',
    roles: 'Roluri',
    moderation: 'Moderare',
    'bunny-health': 'Bunny Health',
    backups: 'Backup-uri',
    account: 'Setări cont',
  };

  return [labels[page]];
}

export function canAccessAdminPage(page: AdminPage, user: AdminUser | null): boolean {
  if (!user) {
    return false;
  }

  const permissions = new Set(user.permission_codes);

  if (page === 'dashboard' || page === 'account') {
    return true;
  }

  if (page === 'roles') {
    return permissions.has('settings.manage_roles') || permissions.has('users.view');
  }

  if (page === 'seo') {
    return permissions.has('settings.view') || permissions.has('settings.edit_home_curation');
  }

  if (page === 'cms-settings') {
    return permissions.has('cms.view') && permissions.has('settings.edit_home_curation');
  }

  const mapping: Partial<Record<AdminPage, string>> = {
    catalog: 'content.view',
    reviews: 'content.view',
    editor: 'content.view',
    media: 'media.view',
    taxonomies: 'taxonomies.view',
    collections: 'taxonomies.view',
    billing: 'commerce.view_billing',
    reporting: 'content.view_financials',
    'price-settings': 'commerce.view_billing',
    'price-plans': 'commerce.view',
    coupons: 'commerce.view',
    'geo-stats': 'commerce.view_billing',
    ads: 'advertising.view',
    'watch-parties': 'content.view',
    'content-creators': 'users.view',
    settings: 'settings.view',
    'home-curation': 'settings.edit_home_curation',
    discovery: 'settings.edit_search_config',
    cms: 'cms.view',
    menus: 'cms.view',
    playback: 'playback.view_sessions',
    users: 'users.view',
    moderation: 'moderation.view_queue',
    'bunny-health': 'settings.edit_home_curation',
    backups: 'settings.manage_backups',
  };

  const requiredPermission = mapping[page];
  return requiredPermission ? permissions.has(requiredPermission) : false;
}

export function firstAvailablePage(user: AdminUser | null): AdminPage {
  const candidates: AdminPage[] = [
    'dashboard',
    'reporting',
    'users',
    'roles',
    'catalog',
    'cms',
    'menus',
    'media',
    'playback',
    'account',
  ];

  return candidates.find((page) => canAccessAdminPage(page, user)) ?? 'dashboard';
}

interface AdminContextType {
  currentPage: AdminPage;
  sidebarCollapsed: boolean;
  selectedContentId: string | null;
  breadcrumbs: string[];
  currentUser: AdminUser | null;
  isAuthenticated: boolean;
  isBooting: boolean;
  isAuthLoading: boolean;
  authError: string | null;
  navigate: (
  page: AdminPage,
  contentId?: string | null,
  breadcrumbs?: string[])
  => void;
  toggleSidebar: () => void;
  /** Resolves to the next step when the API asks for one, or null once signed in. */
  login: (email: string, password: string) => Promise<LoginChallenge | null>;
  verifyLoginCode: (challengeToken: string, code: string) => Promise<LoginChallenge | null>;
  resendLoginCode: (challengeToken: string) => Promise<LoginChallenge>;
  changePasswordOnLogin: (challengeToken: string, password: string, passwordConfirmation: string) => Promise<void>;
  /** Accepts an emailed invitation; signs in when the new account can use the admin panel. */
  acceptInvitation: (token: string, name: string, password: string, passwordConfirmation: string) => Promise<'admin' | 'client'>;
  logout: () => Promise<void>;
  refreshCurrentUser: () => Promise<void>;
  can: (permission: string) => boolean;
  canAccessPage: (page: AdminPage) => boolean;
  setRouteState: (
  page: AdminPage,
  contentId?: string | null,
  breadcrumbs?: string[])
  => void;
  firstAvailablePath: () => string;
}

const AdminContext = createContext<AdminContextType | undefined>(undefined);

export function AdminProvider({ children }: {children: ReactNode;}) {
  const routerNavigate = useRouterNavigate();
  const routerLocation = useLocation();
  const [currentPage, setCurrentPage] = useState<AdminPage>('dashboard');
  const [sidebarCollapsed, setSidebarCollapsed] = useState(false);
  const [selectedContentId, setSelectedContentId] = useState<string | null>(
    null
  );
  const [breadcrumbs, setBreadcrumbs] = useState<string[]>(['Panou']);
  const [accessToken, setAccessToken] = useState<string | null>(() =>
    localStorage.getItem(ACCESS_TOKEN_STORAGE_KEY),
  );
  const [currentUser, setCurrentUser] = useState<AdminUser | null>(null);
  const [isBooting, setIsBooting] = useState(true);
  const [isAuthLoading, setIsAuthLoading] = useState(false);
  const [authError, setAuthError] = useState<string | null>(null);

  useLayoutEffect(() => {
    setAccessTokenGetter(() => accessToken);
  }, [accessToken]);

  async function refreshCurrentUser() {
    if (!accessToken) {
      setCurrentUser(null);
      setIsBooting(false);
      return;
    }

    try {
      const response = await adminApi.me();
      setCurrentUser(response.user);
      setAuthError(null);
      setCurrentPage((page) =>
        canAccessAdminPage(page, response.user) ? page : firstAvailablePage(response.user),
      );
    } catch (error) {
      localStorage.removeItem(ACCESS_TOKEN_STORAGE_KEY);
      setAccessToken(null);
      setCurrentUser(null);
      setAuthError(error instanceof Error ? error.message : 'Session expired.');
    } finally {
      setIsBooting(false);
    }
  }

  useEffect(() => {
    void refreshCurrentUser();
  }, [accessToken]);

  const navigate = (
  page: AdminPage,
  contentId: string | null = null,
  newBreadcrumbs?: string[]) =>
  {
    if (!canAccessAdminPage(page, currentUser)) {
      return;
    }
    setCurrentPage(page);
    setSelectedContentId(contentId);
    if (newBreadcrumbs) {
      setBreadcrumbs(newBreadcrumbs);
    } else {
      setBreadcrumbs(defaultBreadcrumb(page));
    }
    routerNavigate(adminPathForPage(page, contentId));
  };
  const toggleSidebar = () => setSidebarCollapsed(!sidebarCollapsed);
  const can = (permission: string) =>
  currentUser?.permission_codes.includes(permission) ?? false;
  const canAccessPage = (page: AdminPage) => canAccessAdminPage(page, currentUser);
  const setRouteState = (
  page: AdminPage,
  contentId: string | null = null,
  newBreadcrumbs?: string[]) =>
  {
    setCurrentPage(page);
    setSelectedContentId(contentId);
    setBreadcrumbs(newBreadcrumbs ?? defaultBreadcrumb(page));
  };
  const firstAvailablePath = () => adminPathForPage(firstAvailablePage(currentUser));

  function applySession(response: { token: string; user: AdminUser }, forceLanding = false) {
    localStorage.setItem(ACCESS_TOKEN_STORAGE_KEY, response.token);
    setAccessToken(response.token);
    setCurrentUser(response.user);
    setAuthError(null);
    const nextPage = firstAvailablePage(response.user);
    setCurrentPage(nextPage);
    setBreadcrumbs(defaultBreadcrumb(nextPage));
    if (forceLanding || routerLocation.pathname === '/' || routerLocation.pathname === '/login') {
      routerNavigate(adminPathForPage(nextPage), { replace: true });
    } else {
      routerNavigate(`${routerLocation.pathname}${routerLocation.search}`, { replace: true });
    }
  }

  async function handleLoginResult(run: () => Promise<LoginResult>): Promise<LoginChallenge | null> {
    setIsAuthLoading(true);
    setAuthError(null);

    try {
      const response = await run();
      if (isLoginChallenge(response)) {
        return response;
      }
      applySession(response);
      return null;
    } finally {
      setIsAuthLoading(false);
      setIsBooting(false);
    }
  }

  function login(email: string, password: string) {
    return handleLoginResult(() => adminApi.login(email, password));
  }

  function verifyLoginCode(challengeToken: string, code: string) {
    return handleLoginResult(() => adminApi.verifyLoginCode(challengeToken, code));
  }

  function resendLoginCode(challengeToken: string) {
    return adminApi.resendLoginCode(challengeToken);
  }

  async function changePasswordOnLogin(challengeToken: string, password: string, passwordConfirmation: string) {
    await handleLoginResult(() => adminApi.changePasswordOnLogin(challengeToken, password, passwordConfirmation));
  }

  async function acceptInvitation(token: string, name: string, password: string, passwordConfirmation: string) {
    const response = await adminApi.acceptInvitation(token, {
      name,
      password,
      password_confirmation: passwordConfirmation,
    });
    if (response.redirect_app === 'admin') {
      applySession(response, true);
      setIsBooting(false);
    }
    return response.redirect_app;
  }

  async function logout() {
    try {
      await adminApi.logout();
    } catch {
      // Ignore logout API failures and clear local session anyway.
    }

    localStorage.removeItem(ACCESS_TOKEN_STORAGE_KEY);
    setAccessToken(null);
    setCurrentUser(null);
    setCurrentPage('dashboard');
    setSelectedContentId(null);
    setBreadcrumbs(defaultBreadcrumb('dashboard'));
    routerNavigate('/login', { replace: true });
  }

  return (
    <AdminContext.Provider
      value={{
        currentPage,
        sidebarCollapsed,
        selectedContentId,
        breadcrumbs,
        currentUser,
        isAuthenticated: currentUser !== null,
        isBooting,
        isAuthLoading,
        authError,
        navigate,
        toggleSidebar,
        login,
        verifyLoginCode,
        resendLoginCode,
        changePasswordOnLogin,
        acceptInvitation,
        logout,
        refreshCurrentUser,
        can,
        canAccessPage,
        setRouteState,
        firstAvailablePath
      }}>
      
      {children}
    </AdminContext.Provider>);

}
export function useAdmin() {
  const context = useContext(AdminContext);
  if (context === undefined) {
    throw new Error('useAdmin must be used within an AdminProvider');
  }
  return context;
}
