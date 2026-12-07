import { useEffect, useMemo, useState } from "react";
import { BadgeCheckIcon, EditIcon, MailIcon, PlusIcon, TrashIcon, UsersIcon, WalletIcon, XIcon } from "lucide-react";
import { Link, useSearchParams } from "react-router-dom";
import { DataTable } from "../components/shared/DataTable";
import { Badge } from "../components/shared/Badge";
import { Modal } from "../components/shared/Modal";
import { FormField } from "../components/shared/FormField";
import { useAdmin } from "../hooks/useAdmin";
import { adminApi, BULK_DELETE_USERS_LIMIT } from "../lib/api";
import {
  AdminInvitation,
  AdminRole,
  AdminUser,
  AdminUserContentOption,
  BulkDeleteUsersResult,
  BulkDeleteUsersSkipReason,
} from "../types";
import { Button } from "../components/ui/button";
import { Card, CardContent } from "../components/ui/card";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "../components/ui/tabs";
import { cn } from "../lib/utils";

interface EditFormState {
  id: number | null;
  name: string;
  email: string;
  status: "active" | "suspended";
  preferred_locale: "en" | "ro" | "ru";
  is_test_account: boolean;
  role_ids: number[];
  assigned_content_ids: number[];
}

interface InviteFormState {
  name: string;
  email: string;
  role_ids: number[];
  assigned_content_ids: number[];
  expires_in_hours: number;
}

interface WalletFormState {
  userId: number;
  userName: string;
  userEmail: string;
  currentBalance: number;
  currency: string;
  operation: "add" | "set";
  amount: string;
  reason: string;
}

function isInvitationOpen(invitation: AdminInvitation) {
  return invitation.status === "pending" && (!invitation.expires_at || new Date(invitation.expires_at) > new Date());
}

type InvitationState = "open" | "expired" | "accepted" | "cancelled";

/** The state shown to the admin: a pending invitation past its date is expired, whatever the row says. */
function invitationState(invitation: AdminInvitation): InvitationState {
  if (invitation.status === "accepted") return "accepted";
  if (invitation.status === "cancelled") return "cancelled";
  return isInvitationOpen(invitation) ? "open" : "expired";
}

/** Accepted invitations are final; every other one can still be cancelled (an expired link is closed for good). */
function isInvitationCancellable(invitation: AdminInvitation) {
  const state = invitationState(invitation);
  return state === "open" || state === "expired";
}

const INVITATION_STATES: Record<InvitationState, { label: string; variant: "published" | "ready" | "archived" | "draft" }> = {
  open: { label: "În așteptare", variant: "ready" },
  expired: { label: "Expirată", variant: "draft" },
  accepted: { label: "Acceptată", variant: "published" },
  cancelled: { label: "Anulată", variant: "archived" },
};

function invitationBadge(invitation: AdminInvitation) {
  return INVITATION_STATES[invitationState(invitation)];
}

const shortDateTime = new Intl.DateTimeFormat("ro-RO", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" });
function formatShortDate(value: string | null) {
  return value ? shortDateTime.format(new Date(value)) : "—";
}

function pluralInvitatii(count: number) {
  return count === 1 ? "1 invitație" : `${count} invitații`;
}

function formatDate(value: string | null) {
  if (!value) return "N/A";
  return new Date(value).toLocaleString();
}

function userStatusLabel(status: AdminUser["status"]) {
  if (status === "pending_verification") return "Așteaptă confirmarea";
  return status === "active" ? "Activ" : "Suspendat";
}

const BULK_DELETE_SKIP_LABELS: Record<BulkDeleteUsersSkipReason, string> = {
  self: "este contul tău",
  last_admin: "este ultimul administrator activ",
  forbidden: "are permisiuni pe care tu nu le ai",
  not_found: "nu mai există",
  already_deleted: "era deja șters",
};

function pluralConturi(count: number) {
  return count === 1 ? "1 cont" : `${count} conturi`;
}

function formatMoney(amount: number, currency = "MDL") {
  return new Intl.NumberFormat("ro-MD", {
    style: "currency",
    currency,
    minimumFractionDigits: 2,
  }).format(amount);
}

export function Users() {
  const { can, currentUser } = useAdmin();
  const [users, setUsers] = useState<AdminUser[]>([]);
  const [invitations, setInvitations] = useState<AdminInvitation[]>([]);
  const [roles, setRoles] = useState<AdminRole[]>([]);
  const [contentOptions, setContentOptions] = useState<AdminUserContentOption[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [inviteResultUrl, setInviteResultUrl] = useState<string | null>(null);
  const [isInviteModalOpen, setIsInviteModalOpen] = useState(false);
  const [isEditModalOpen, setIsEditModalOpen] = useState(false);
  const [walletState, setWalletState] = useState<WalletFormState | null>(null);
  const [inviteState, setInviteState] = useState<InviteFormState>({
    name: "",
    email: "",
    role_ids: [],
    assigned_content_ids: [],
    expires_in_hours: 72,
  });
  const [editState, setEditState] = useState<EditFormState>({
    id: null,
    name: "",
    email: "",
    status: "active",
    preferred_locale: "ro",
    is_test_account: false,
    role_ids: [],
    assigned_content_ids: [],
  });
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [verifyingUserId, setVerifyingUserId] = useState<number | null>(null);
  const [selectedUserKeys, setSelectedUserKeys] = useState<Set<string>>(new Set());
  // Accounts shown in the delete confirmation: one row's trash button, or the selection.
  const [deleteTargets, setDeleteTargets] = useState<AdminUser[] | null>(null);
  const [searchParams, setSearchParams] = useSearchParams();
  const activeTab = searchParams.get("tab") === "invitations" ? "invitations" : "users";
  const [invitationFilter, setInvitationFilter] = useState<InvitationState | "all">("all");
  const [selectedInvitationKeys, setSelectedInvitationKeys] = useState<Set<string>>(new Set());
  const [cancelTargets, setCancelTargets] = useState<AdminInvitation[] | null>(null);
  const [isBulkCancelling, setIsBulkCancelling] = useState(false);
  const [isBulkDeleting, setIsBulkDeleting] = useState(false);
  const [bulkDeleteSkipped, setBulkDeleteSkipped] = useState<BulkDeleteUsersResult["skipped"]>([]);

  async function loadData() {
    setIsLoading(true);
    setError(null);

    try {
      const [usersResponse, rolesResponse] = await Promise.all([
        adminApi.getUsers(),
        adminApi.getRoles(),
      ]);
      setUsers(usersResponse.users);
      setInvitations(usersResponse.invitations);
      setContentOptions(usersResponse.content_options);
      setRoles(rolesResponse.roles);
      setInviteState((current) => ({
        ...current,
        role_ids:
          current.role_ids.length > 0
            ? current.role_ids
            : rolesResponse.roles.slice(0, 1).map((role) => role.id),
      }));
    } catch (loadError) {
      setError(loadError instanceof Error ? loadError.message : "Nu am putut încărca utilizatorii.");
    } finally {
      setIsLoading(false);
    }
  }

  useEffect(() => {
    void loadData();
  }, []);

  const canBulkDelete = can("users.delete");
  const isUserSelectable = (user: AdminUser) => canBulkDelete && currentUser?.id !== user.id;
  const selectedUsers = users.filter((user) => selectedUserKeys.has(String(user.id)) && isUserSelectable(user));
  const deleteCount = deleteTargets?.length ?? 0;

  // Drop selections for rows that are no longer listed (deleted, reloaded).
  useEffect(() => {
    setSelectedUserKeys((current) => {
      const existing = new Set(users.map((user) => String(user.id)));
      const next = new Set([...current].filter((key) => existing.has(key)));
      return next.size === current.size ? current : next;
    });
  }, [users]);

  const canInvite = can("users.invite");
  const invitationCounts = useMemo(() => {
    const counts: Record<InvitationState | "all", number> = { all: invitations.length, open: 0, expired: 0, accepted: 0, cancelled: 0 };
    invitations.forEach((invitation) => { counts[invitationState(invitation)] += 1; });
    return counts;
  }, [invitations]);
  const visibleInvitations = useMemo(
    () => invitationFilter === "all" ? invitations : invitations.filter((invitation) => invitationState(invitation) === invitationFilter),
    [invitations, invitationFilter],
  );
  const isInvitationSelectable = (invitation: AdminInvitation) => canInvite && isInvitationCancellable(invitation);
  const selectedInvitations = visibleInvitations.filter((invitation) => selectedInvitationKeys.has(String(invitation.id)) && isInvitationSelectable(invitation));
  const cancelCount = cancelTargets?.length ?? 0;

  // A selection never hides rows: drop keys that are no longer cancellable or no longer shown.
  useEffect(() => {
    setSelectedInvitationKeys((current) => {
      const allowed = new Set(visibleInvitations.filter(isInvitationCancellable).map((invitation) => String(invitation.id)));
      const next = new Set([...current].filter((key) => allowed.has(key)));
      return next.size === current.size ? current : next;
    });
  }, [visibleInvitations]);

  function setActiveTab(tab: string) {
    setSearchParams((current) => {
      const next = new URLSearchParams(current);
      if (tab === "invitations") next.set("tab", "invitations"); else next.delete("tab");
      return next;
    }, { replace: true });
  }

  const invitationColumns = [
    {
      key: "email",
      header: "Invitat",
      sortValue: (invitation: AdminInvitation) => invitation.email,
      render: (invitation: AdminInvitation) => (
        <div className="flex items-center gap-3">
          <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-md border bg-muted">
            <MailIcon className="h-4 w-4 text-muted-foreground" />
          </div>
          <div className="min-w-0">
            <div className="truncate font-medium">{invitation.email}</div>
            {invitation.name ? <div className="truncate text-xs text-muted-foreground">{invitation.name}</div> : null}
            {invitation.content_creator ? (
              <div className="mt-0.5 truncate text-[11px] font-medium text-violet-700">
                pentru titularul {invitation.content_creator.code ?? `#${invitation.content_creator.id}`} · {invitation.content_creator.name}
              </div>
            ) : null}
          </div>
        </div>
      ),
    },
    {
      key: "roles",
      header: "Roluri",
      sortValue: (invitation: AdminInvitation) => invitation.role_names.join(", "),
      render: (invitation: AdminInvitation) => (
        <div className="flex max-w-[14rem] flex-wrap gap-1.5">
          {invitation.role_names.length > 0
            ? invitation.role_names.map((role) => <Badge key={role} variant="draft">{role}</Badge>)
            : <span className="text-xs text-muted-foreground">Fără roluri</span>}
        </div>
      ),
    },
    {
      key: "scope",
      header: "Filme",
      render: (invitation: AdminInvitation) => (
        <span className="whitespace-nowrap text-xs text-muted-foreground">
          {invitation.assigned_content_ids.length > 0 ? `${invitation.assigned_content_ids.length} atribuite` : "Toate filmele"}
        </span>
      ),
    },
    {
      key: "status",
      header: "Stare",
      sortValue: (invitation: AdminInvitation) => invitationBadge(invitation).label,
      render: (invitation: AdminInvitation) => <Badge className="whitespace-nowrap" variant={invitationBadge(invitation).variant}>{invitationBadge(invitation).label}</Badge>,
    },
    {
      key: "created_at",
      header: "Trimisă",
      sortValue: (invitation: AdminInvitation) => invitation.created_at,
      render: (invitation: AdminInvitation) => <span className="whitespace-nowrap text-sm tabular-nums">{formatShortDate(invitation.created_at)}</span>,
    },
    {
      key: "expires_at",
      header: "Expiră / acceptată",
      sortValue: (invitation: AdminInvitation) => invitation.accepted_at ?? invitation.expires_at,
      render: (invitation: AdminInvitation) => (
        <span className="whitespace-nowrap text-sm tabular-nums text-muted-foreground">
          {invitation.accepted_at ? `Acceptată ${formatShortDate(invitation.accepted_at)}` : formatShortDate(invitation.expires_at)}
        </span>
      ),
    },
    {
      key: "actions",
      header: "",
      render: (invitation: AdminInvitation) =>
        isInvitationSelectable(invitation) ? (
          <div className="flex justify-end">
            <Button
              variant="ghost"
              size="icon"
              disabled={isBulkCancelling}
              onClick={(event) => {
                event.stopPropagation();
                openBulkCancel([invitation]);
              }}
              title="Anulează invitația: linkul din email nu mai funcționează"
              aria-label={`Anulează invitația pentru ${invitation.email}`}
            >
              <XIcon className="h-4 w-4 text-red-500" />
            </Button>
          </div>
        ) : null,
    },
  ];

  const roleOptions = useMemo(
    () => roles.map((role) => ({ label: role.name, value: role.id })),
    [roles],
  );

  const userColumns = [
    {
      key: "name",
      header: "Utilizator",
      render: (user: AdminUser) => (
        <div className="flex items-center gap-3">
          <div className="flex h-9 w-9 items-center justify-center rounded-md border bg-muted text-sm font-medium">
            {user.name.charAt(0).toUpperCase()}
          </div>
          <div>
            <div className="font-medium">{user.name}</div>
            <div className="text-xs text-muted-foreground">{user.email}</div>
            <div className={`mt-1 text-xs ${user.email_verified_at ? "text-emerald-700" : "text-amber-700"}`}>
              {user.email_verified_at ? "Email confirmat" : "Email neconfirmat"}
            </div>
            {(user.holders ?? []).length > 0 ? (
              <Link to="/creators" className="mt-1 inline-flex flex-wrap gap-1" title="Contul titularului (portal producător)">
                {(user.holders ?? []).map((holder) => (
                  <span key={holder.id} className="inline-flex items-center gap-1 rounded border border-violet-200 bg-violet-50 px-1.5 py-0.5 text-[11px] font-medium text-violet-800">
                    Titular {holder.code ?? `#${holder.id}`} · {holder.name}
                  </span>
                ))}
              </Link>
            ) : null}
          </div>
        </div>
      ),
    },
    {
      key: "roles",
      header: "Roluri",
      render: (user: AdminUser) => (
        <div className="flex flex-wrap gap-2">
          {user.roles.map((role) => (
            <Badge key={role.id} variant="draft">
              {role.name}
            </Badge>
          ))}
        </div>
      ),
    },
    {
      key: "scope",
      header: "Filme atribuite",
      render: (user: AdminUser) => (
        <div className="flex max-w-md flex-wrap gap-2">
          {user.assigned_contents.length > 0 ? (
            user.assigned_contents.slice(0, 4).map((content) => (
              <Badge key={`${user.id}-${content.id}`} variant="ready">
                {content.title ?? content.slug ?? `#${content.id}`}
              </Badge>
            ))
          ) : (
            <span className="text-xs text-muted-foreground">
              {(user.holders ?? []).length > 0 ? "Filmele titularului" : user.content_scope_assigned ? "Niciun film atribuit" : "Toate filmele"}
            </span>
          )}
          {user.assigned_contents.length > 4 ? (
            <Badge variant="draft">+{user.assigned_contents.length - 4}</Badge>
          ) : null}
        </div>
      ),
    },
    {
      key: "status",
      header: "Stare",
      render: (user: AdminUser) => (
        <Badge variant={user.status === "active" ? "published" : user.status === "pending_verification" ? "ready" : "archived"}>
          {userStatusLabel(user.status)}
        </Badge>
      ),
    },
    {
      key: "wallet",
      header: "Sold cont",
      render: (user: AdminUser) => (
        <div>
          <div className="font-semibold tabular-nums">
            {formatMoney(user.wallet?.balance_amount ?? 0, user.wallet?.currency ?? "MDL")}
          </div>
          {!user.wallet ? <div className="text-xs text-muted-foreground">Portofel neinițializat</div> : null}
        </div>
      ),
    },
    {
      key: "last_seen_at",
      header: "Ultima activitate",
      render: (user: AdminUser) => formatDate(user.last_seen_at),
    },
    {
      key: "actions",
      header: "",
      render: (user: AdminUser) =>
        can("users.edit") ? (
          <div className="flex items-center justify-end gap-1">
            {!user.email_verified_at ? (
              <Button
                variant="outline"
                size="sm"
                disabled={verifyingUserId === user.id}
                onClick={(event) => {
                  event.stopPropagation();
                  void handleVerifyEmail(user);
                }}
                title="Confirmă manual adresa de email"
              >
                <BadgeCheckIcon className="h-4 w-4" />
                {verifyingUserId === user.id ? "Se confirmă..." : "Confirmă emailul"}
              </Button>
            ) : null}
            <Button
              variant="outline"
              size="sm"
              onClick={(event) => {
                event.stopPropagation();
                setSuccessMessage(null);
                setInviteResultUrl(null);
                setWalletState({
                  userId: user.id,
                  userName: user.name,
                  userEmail: user.email,
                  currentBalance: user.wallet?.balance_amount ?? 0,
                  currency: user.wallet?.currency ?? "MDL",
                  operation: "add",
                  amount: "",
                  reason: "",
                });
              }}
              title="Modifică soldul"
            >
              <WalletIcon className="h-4 w-4" />
              Sold
            </Button>
            {user.status !== "pending_verification" ? (
              <Button
                variant="ghost"
                size="icon"
                onClick={(event) => {
                  event.stopPropagation();
                  setSuccessMessage(null);
                  setInviteResultUrl(null);
                  setEditState({
                    id: user.id,
                    name: user.name,
                    email: user.email,
                    status: user.status,
                    preferred_locale: user.preferred_locale,
                    is_test_account: Boolean(user.is_test_account),
                    role_ids: user.roles.map((role) => role.id),
                    assigned_content_ids: user.assigned_content_ids,
                  });
                  setIsEditModalOpen(true);
                }}
                title="Editează utilizatorul"
              >
                <EditIcon className="h-4 w-4" />
              </Button>
            ) : null}
            {can("users.delete") && currentUser?.id !== user.id ? (
              <Button
                variant="ghost"
                size="icon"
                disabled={isBulkDeleting}
                onClick={(event) => {
                  event.stopPropagation();
                  openDelete([user]);
                }}
                title="Șterge utilizatorul"
              >
                <TrashIcon className="h-4 w-4 text-red-500" />
              </Button>
            ) : null}
          </div>
        ) : null,
    },
  ];

  async function handleInviteSubmit() {
    setIsSubmitting(true);
    setError(null);
    setSuccessMessage(null);
    setInviteResultUrl(null);

    try {
      const response = await adminApi.inviteUser(inviteState);
      setSuccessMessage("Invitația a fost trimisă.");
      setInviteResultUrl(response.accept_url);
      setIsInviteModalOpen(false);
      setInviteState({
        name: "",
        email: "",
        role_ids: roles.slice(0, 1).map((role) => role.id),
        assigned_content_ids: [],
        expires_in_hours: 72,
      });
      await loadData();
    } catch (submitError) {
      setError(submitError instanceof Error ? submitError.message : "Nu am putut trimite invitația.");
    } finally {
      setIsSubmitting(false);
    }
  }

  async function handleUserSave() {
    if (editState.id === null) return;

    setIsSubmitting(true);
    setError(null);
    setSuccessMessage(null);

    try {
      await adminApi.updateUser(editState.id, {
        name: editState.name,
        email: editState.email,
        status: editState.status,
        role_ids: editState.role_ids,
        assigned_content_ids: editState.assigned_content_ids,
        preferred_locale: editState.preferred_locale,
        is_test_account: editState.is_test_account,
      });
      setSuccessMessage("Utilizatorul a fost actualizat.");
      setIsEditModalOpen(false);
      await loadData();
    } catch (submitError) {
      setError(submitError instanceof Error ? submitError.message : "Nu am putut actualiza utilizatorul.");
    } finally {
      setIsSubmitting(false);
    }
  }

  function openDelete(targets: AdminUser[]) {
    if (targets.length === 0) return;
    setError(null);
    setSuccessMessage(null);
    setInviteResultUrl(null);
    setBulkDeleteSkipped([]);
    setDeleteTargets(targets);
  }

  // One invitation or many: the same confirmation and the bulk endpoint (accepted ones are skipped).
  function openBulkCancel(targets: AdminInvitation[]) {
    if (targets.length === 0) return;
    setError(null);
    setSuccessMessage(null);
    setInviteResultUrl(null);
    setCancelTargets(targets);
  }

  async function handleBulkCancel() {
    const ids = (cancelTargets ?? []).map((invitation) => invitation.id);
    if (ids.length === 0) return;
    setIsBulkCancelling(true);
    setError(null);
    const updated = new Map<number, AdminInvitation>();
    const skipped: string[] = [];
    try {
      for (let offset = 0; offset < ids.length; offset += BULK_DELETE_USERS_LIMIT) {
        const response = await adminApi.bulkCancelInvitations(ids.slice(offset, offset + BULK_DELETE_USERS_LIMIT));
        response.invitations.forEach((invitation) => updated.set(invitation.id, invitation));
        response.skipped.forEach((item) => skipped.push(`${item.email ?? `#${item.id}`} (${item.reason === "accepted" ? "deja acceptată" : "nu mai există"})`));
      }
    } catch (submitError) {
      setError(
        (submitError instanceof Error ? submitError.message : "Nu am putut anula invitațiile selectate.")
          + (updated.size > 0 ? ` ${pluralInvitatii(updated.size)} au fost totuși anulate înainte de eroare.` : ""),
      );
    } finally {
      setInvitations((current) => current.map((item) => updated.get(item.id) ?? item));
      setSelectedInvitationKeys(new Set());
      if (updated.size > 0) {
        setSuccessMessage(
          `${updated.size === 1 ? "1 invitație a fost anulată" : `${updated.size} invitații au fost anulate`}; linkurile din email nu mai funcționează.`
            + (skipped.length > 0 ? ` Sărite: ${skipped.join(", ")}.` : ""),
        );
      } else if (skipped.length > 0) {
        setError(`Nicio invitație nu a fost anulată. Sărite: ${skipped.join(", ")}.`);
      }
      setIsBulkCancelling(false);
      setCancelTargets(null);
    }
  }

  // Single and bulk delete both go through the bulk endpoint: same rules, and refusals
  // (own account, last administrator, ...) come back as skipped rows with a reason.
  async function handleBulkDelete() {
    const ids = (deleteTargets ?? []).map((user) => user.id);
    if (ids.length === 0) return;

    setIsBulkDeleting(true);
    setError(null);

    const deletedIds: number[] = [];
    const skipped: BulkDeleteUsersResult["skipped"] = [];

    try {
      for (let offset = 0; offset < ids.length; offset += BULK_DELETE_USERS_LIMIT) {
        const response = await adminApi.bulkDeleteUsers(ids.slice(offset, offset + BULK_DELETE_USERS_LIMIT));
        deletedIds.push(...response.deleted_ids);
        skipped.push(...response.skipped);
      }
    } catch (submitError) {
      setError(
        (submitError instanceof Error ? submitError.message : "Nu am putut șterge conturile selectate.")
          + (deletedIds.length > 0 ? ` ${pluralConturi(deletedIds.length)} au fost totuși șterse înainte de eroare.` : ""),
      );
    } finally {
      // Accounts deleted meanwhile (or missing) are gone too, so drop them from the list.
      const removed = new Set([
        ...deletedIds,
        ...skipped.filter((item) => item.reason === "already_deleted" || item.reason === "not_found").map((item) => item.id),
      ]);
      const emailsById = new Map(users.map((user) => [user.id, user.email]));
      setUsers((current) => current.filter((user) => !removed.has(user.id)));
      setSelectedUserKeys((current) => new Set([...current].filter((key) => !removed.has(Number(key)))));
      setBulkDeleteSkipped(skipped.map((item) => ({ ...item, email: item.email ?? emailsById.get(item.id) ?? null })));
      if (deletedIds.length > 0) {
        setSuccessMessage(
          deletedIds.length === 1 ? "1 cont a fost șters." : `${deletedIds.length} conturi au fost șterse.`,
        );
      }
      setIsBulkDeleting(false);
      setDeleteTargets(null);
    }
  }

  async function handleVerifyEmail(user: AdminUser) {
    const confirmed = window.confirm(
      `Confirmi manual adresa ${user.email}? Utilizatorul nu va mai avea nevoie de codul primit pe email.`,
    );
    if (!confirmed) return;

    setVerifyingUserId(user.id);
    setError(null);
    setSuccessMessage(null);
    setInviteResultUrl(null);

    try {
      const response = await adminApi.verifyUserEmail(user.id);
      setUsers((current) => current.map((item) => (item.id === response.user.id ? response.user : item)));
      setSuccessMessage(
        response.already_verified
          ? `Emailul utilizatorului ${user.name} era deja confirmat.`
          : `Emailul utilizatorului ${user.name} a fost confirmat, iar contul poate fi folosit.`,
      );
    } catch (submitError) {
      setError(submitError instanceof Error ? submitError.message : "Nu am putut confirma emailul utilizatorului.");
    } finally {
      setVerifyingUserId(null);
    }
  }

  async function handleWalletSave() {
    if (!walletState) return;

    const amount = Number(walletState.amount);
    if (!Number.isFinite(amount) || amount < 0 || (walletState.operation === "add" && amount <= 0)) {
      setError("Introdu o sumă validă.");
      return;
    }

    setIsSubmitting(true);
    setError(null);
    setSuccessMessage(null);

    try {
      const response = await adminApi.adjustUserWallet(walletState.userId, {
        operation: walletState.operation,
        amount,
        reason: walletState.reason.trim() || undefined,
      });
      setSuccessMessage(
        `Soldul utilizatorului ${walletState.userName} este acum ${formatMoney(response.wallet.balance_amount, response.wallet.currency)}.`,
      );
      setWalletState(null);
      await loadData();
    } catch (submitError) {
      setError(submitError instanceof Error ? submitError.message : "Nu am putut modifica soldul utilizatorului.");
    } finally {
      setIsSubmitting(false);
    }
  }

  function toggleSelection(values: number[], value: number) {
    return values.includes(value) ? values.filter((item) => item !== value) : [...values, value];
  }

  const walletAmount = Number(walletState?.amount ?? "");
  const walletAmountIsValid = walletState !== null
    && walletState.amount.trim() !== ""
    && Number.isFinite(walletAmount)
    && walletAmount >= 0
    && (walletState.operation === "add" || Math.round(walletAmount * 100) !== Math.round(walletState.currentBalance * 100))
    && (walletState.operation === "set" || walletAmount > 0);
  const walletPreview = walletState && walletAmountIsValid
    ? walletState.operation === "add"
      ? walletState.currentBalance + walletAmount
      : walletAmount
    : walletState?.currentBalance ?? 0;

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
        <div className="page-header">
          <h1 className="page-title">Utilizatori și acces</h1>
          <p className="page-description">
            Conturile platformei, invitațiile trimise și rolurile pe care le primesc.
          </p>
        </div>

        {can("users.invite") ? (
          <Button onClick={() => setIsInviteModalOpen(true)}>
            <PlusIcon className="mr-2 h-4 w-4" />
            Invită utilizator
          </Button>
        ) : null}
      </div>

      {error ? (
        <div className="rounded-md border border-destructive/20 bg-destructive/5 px-4 py-3 text-sm text-destructive">
          {error}
        </div>
      ) : null}

      {successMessage ? (
        <div className="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
          <p>{successMessage}</p>
          {inviteResultUrl ? (
            <a href={inviteResultUrl} target="_blank" rel="noreferrer" className="mt-1 inline-block font-medium underline">
              Deschide linkul de invitație
            </a>
          ) : null}
        </div>
      ) : null}

      {bulkDeleteSkipped.length > 0 ? (
        <div className="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
          <div className="flex items-start justify-between gap-4">
            <p className="font-medium">
              {bulkDeleteSkipped.length === 1 ? "1 cont a fost sărit:" : `${bulkDeleteSkipped.length} conturi au fost sărite:`}
            </p>
            <button type="button" className="text-xs underline" onClick={() => setBulkDeleteSkipped([])}>
              Închide
            </button>
          </div>
          <ul className="mt-2 list-disc space-y-1 pl-5">
            {bulkDeleteSkipped.map((item) => (
              <li key={item.id}>
                <span className="break-all">{item.email ?? `#${item.id}`}</span> — {BULK_DELETE_SKIP_LABELS[item.reason] ?? item.message}
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      <Tabs value={activeTab} onValueChange={setActiveTab}>
        <TabsList className="h-auto rounded-none border-b bg-transparent p-0">
          {([
            ["users", "Utilizatori", UsersIcon, users.length],
            ["invitations", "Invitații", MailIcon, invitationCounts.open],
          ] as const).map(([value, label, Icon, count]) => (
            <TabsTrigger
              key={value}
              value={value}
              className="-mb-px gap-2 rounded-none border-b-2 border-transparent px-4 py-2.5 data-[state=active]:border-foreground data-[state=active]:shadow-none"
            >
              <Icon className="h-4 w-4" />
              {label}
              <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-medium tabular-nums text-muted-foreground">
                {isLoading ? "…" : count}
              </span>
            </TabsTrigger>
          ))}
        </TabsList>

        <TabsContent value="users" className="mt-4">
          {isLoading ? (
            <Card>
              <CardContent className="p-10 text-center text-muted-foreground">Se încarcă utilizatorii...</CardContent>
            </Card>
          ) : (
            <DataTable
              data={users}
              columns={userColumns}
              keyExtractor={(user) => String(user.id)}
              searchPlaceholder="Caută după nume, email sau rol..."
              selectedKeys={selectedUserKeys}
              onSelectedKeysChange={setSelectedUserKeys}
              isRowSelectable={isUserSelectable}
              actions={
                canBulkDelete && selectedUsers.length > 0 ? (
                  <>
                    <Button variant="outline" size="sm" onClick={() => setSelectedUserKeys(new Set())} disabled={isBulkDeleting}>
                      Deselectează
                    </Button>
                    <Button variant="destructive" size="sm" onClick={() => openDelete(selectedUsers)} disabled={isBulkDeleting}>
                      <TrashIcon className="h-4 w-4" />
                      Șterge selectații ({selectedUsers.length})
                    </Button>
                  </>
                ) : null
              }
            />
          )}
        </TabsContent>

        <TabsContent value="invitations" className="mt-4 space-y-3">
          <div className="flex flex-wrap gap-2" role="group" aria-label="Filtrează invitațiile după stare">
            {([
              ["all", "Toate"],
              ["open", INVITATION_STATES.open.label],
              ["expired", "Expirate"],
              ["accepted", "Acceptate"],
              ["cancelled", "Anulate"],
            ] as Array<[InvitationState | "all", string]>).map(([value, label]) => (
              <button
                key={value}
                type="button"
                aria-pressed={invitationFilter === value}
                onClick={() => setInvitationFilter(value)}
                className={cn(
                  "inline-flex items-center gap-2 rounded-full border px-3 py-1 text-sm font-medium transition",
                  invitationFilter === value ? "border-foreground bg-foreground text-background" : "border-border bg-background text-muted-foreground hover:border-foreground/40 hover:text-foreground",
                )}
              >
                {label}
                <span className="tabular-nums opacity-70">{invitationCounts[value]}</span>
              </button>
            ))}
          </div>
          {isLoading ? (
            <Card>
              <CardContent className="p-10 text-center text-muted-foreground">Se încarcă invitațiile...</CardContent>
            </Card>
          ) : invitations.length === 0 ? (
            <Card>
              <CardContent className="flex flex-col items-center gap-3 p-10 text-center text-sm text-muted-foreground">
                <MailIcon className="h-6 w-6" />
                Nu există invitații încă.
                {canInvite ? (
                  <Button size="sm" onClick={() => setIsInviteModalOpen(true)}>
                    <PlusIcon className="h-4 w-4" />
                    Invită utilizator
                  </Button>
                ) : null}
              </CardContent>
            </Card>
          ) : (
            <DataTable
              data={visibleInvitations}
              columns={invitationColumns}
              keyExtractor={(invitation) => String(invitation.id)}
              searchPlaceholder="Caută după email, nume sau rol..."
              selectedKeys={selectedInvitationKeys}
              onSelectedKeysChange={setSelectedInvitationKeys}
              isRowSelectable={isInvitationSelectable}
              actions={
                canInvite && selectedInvitations.length > 0 ? (
                  <>
                    <Button variant="outline" size="sm" onClick={() => setSelectedInvitationKeys(new Set())} disabled={isBulkCancelling}>
                      Deselectează
                    </Button>
                    <Button variant="destructive" size="sm" onClick={() => openBulkCancel(selectedInvitations)} disabled={isBulkCancelling}>
                      <XIcon className="h-4 w-4" />
                      Anulează selectate ({selectedInvitations.length})
                    </Button>
                  </>
                ) : null
              }
            />
          )}
        </TabsContent>
      </Tabs>

      <Modal
        isOpen={cancelTargets !== null}
        onClose={() => {
          if (!isBulkCancelling) setCancelTargets(null);
        }}
        title={cancelCount === 1 ? "Anulezi invitația?" : `Anulezi ${pluralInvitatii(cancelCount)}?`}
        footer={
          <>
            <Button className="w-full sm:w-auto" variant="outline" onClick={() => setCancelTargets(null)} disabled={isBulkCancelling}>
              Renunță
            </Button>
            <Button className="w-full sm:w-auto" variant="destructive" onClick={() => void handleBulkCancel()} disabled={isBulkCancelling}>
              {isBulkCancelling ? "Se anulează..." : cancelCount === 1 ? "Anulează invitația" : `Anulează ${pluralInvitatii(cancelCount)}`}
            </Button>
          </>
        }
      >
        <div className="space-y-3 text-sm">
          <p className="text-muted-foreground">
            Linkurile din email nu vor mai funcționa. Persoanele pot fi invitate din nou oricând.
          </p>
          <ul className="max-h-56 space-y-1 overflow-y-auto rounded-md border bg-muted/40 p-3">
            {(cancelTargets ?? []).map((invitation) => (
              <li key={invitation.id} className="flex items-center justify-between gap-3">
                <span className="break-all">{invitation.email}</span>
                <Badge variant={invitationBadge(invitation).variant}>{invitationBadge(invitation).label}</Badge>
              </li>
            ))}
          </ul>
        </div>
      </Modal>

      <Modal
        isOpen={deleteTargets !== null}
        onClose={() => {
          if (!isBulkDeleting) setDeleteTargets(null);
        }}
        title={deleteCount === 1 ? "Ștergi contul?" : `Ștergi ${pluralConturi(deleteCount)}?`}
        footer={
          <>
            <Button
              className="w-full sm:w-auto"
              variant="outline"
              onClick={() => setDeleteTargets(null)}
              disabled={isBulkDeleting}
            >
              Anulează
            </Button>
            <Button
              className="w-full sm:w-auto"
              variant="destructive"
              onClick={() => void handleBulkDelete()}
              disabled={isBulkDeleting}
            >
              {isBulkDeleting ? "Se șterge..." : deleteCount === 1 ? "Șterge contul" : `Șterge ${pluralConturi(deleteCount)}`}
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <div className="rounded-lg border border-destructive/20 bg-destructive/5 p-4 text-center">
            <div className="text-3xl font-bold tabular-nums text-destructive">{deleteCount}</div>
            <div className="text-sm text-muted-foreground">
              {deleteCount === 1 ? "cont va fi șters definitiv" : "conturi vor fi șterse definitiv"}
            </div>
          </div>
          <p className="text-sm text-muted-foreground">
            Datele personale, profilurile, sesiunile și accesul se șterg imediat, iar soldul rămas se anulează.
            Tranzacțiile și plățile rămân anonimizate pentru contabilitate. Acțiunea nu poate fi anulată.
          </p>
          <ul className="max-h-48 divide-y overflow-y-auto rounded-md border text-sm">
            {(deleteTargets ?? []).map((user) => (
              <li key={user.id} className="flex items-center justify-between gap-3 px-3 py-2">
                <span className="min-w-0">
                  <span className="block truncate font-medium">{user.name}</span>
                  <span className="block truncate text-xs text-muted-foreground">{user.email}</span>
                </span>
                {user.roles.some((role) => role.name === "Administrator") ? <Badge variant="archived">Administrator</Badge> : null}
              </li>
            ))}
          </ul>
        </div>
      </Modal>

      <Modal
        isOpen={walletState !== null}
        onClose={() => {
          if (!isSubmitting) setWalletState(null);
        }}
        title="Modifică soldul utilizatorului"
        footer={
          <>
            <Button className="w-full sm:w-auto" variant="outline" onClick={() => setWalletState(null)} disabled={isSubmitting}>
              Anulează
            </Button>
            <Button
              className="w-full sm:w-auto"
              onClick={() => void handleWalletSave()}
              disabled={isSubmitting || !walletAmountIsValid || walletPreview > 1000000}
            >
              {isSubmitting ? "Se salvează..." : walletState?.operation === "add" ? "Adaugă bani" : "Setează soldul"}
            </Button>
          </>
        }
      >
        {walletState ? (
          <div className="space-y-5">
            <div className="rounded-lg border bg-muted/30 p-4">
              <p className="break-words font-medium">{walletState.userName}</p>
              <p className="break-all text-sm text-muted-foreground">{walletState.userEmail}</p>
              <div className="mt-4 flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
                <span className="text-sm text-muted-foreground">Sold curent</span>
                <span className="text-2xl font-bold tabular-nums">
                  {formatMoney(walletState.currentBalance, walletState.currency)}
                </span>
              </div>
            </div>

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <button
                type="button"
                aria-pressed={walletState.operation === "add"}
                className={`rounded-lg border p-4 text-left transition ${
                  walletState.operation === "add" ? "border-primary bg-primary/5" : "hover:bg-muted/40"
                }`}
                onClick={() => setWalletState((current) => current ? { ...current, operation: "add", amount: "" } : current)}
              >
                <span className="block font-medium">Adaugă la sold</span>
                <span className="mt-1 block text-xs text-muted-foreground">Suma introdusă se adaugă peste soldul actual.</span>
              </button>
              <button
                type="button"
                aria-pressed={walletState.operation === "set"}
                className={`rounded-lg border p-4 text-left transition ${
                  walletState.operation === "set" ? "border-primary bg-primary/5" : "hover:bg-muted/40"
                }`}
                onClick={() => setWalletState((current) => current ? { ...current, operation: "set", amount: String(current.currentBalance) } : current)}
              >
                <span className="block font-medium">Setează soldul final</span>
                <span className="mt-1 block text-xs text-muted-foreground">Înlocuiește soldul actual cu suma introdusă.</span>
              </button>
            </div>

            <FormField
              label={walletState.operation === "add" ? "Suma de adăugat (MDL)" : "Soldul final (MDL)"}
              type="number"
              min={walletState.operation === "add" ? "0.01" : "0"}
              max="1000000"
              step="0.01"
              inputMode="decimal"
              value={walletState.amount}
              onChange={(event) => setWalletState((current) => current ? { ...current, amount: event.target.value } : current)}
              helperText="Sunt acceptate maximum două zecimale."
            />

            <FormField
              label="Motiv / notă internă"
              type="textarea"
              rows={3}
              maxLength={500}
              value={walletState.reason}
              onChange={(event) => setWalletState((current) => current ? { ...current, reason: event.target.value } : current)}
              placeholder="Ex.: bonus promoțional, corectarea unei plăți..."
            />

            <div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
              <div className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                <span>Sold după modificare</span>
                <strong className="text-lg tabular-nums">{formatMoney(walletPreview, walletState.currency)}</strong>
              </div>
              <p className="mt-2 text-xs text-amber-800">Modificarea va fi salvată în istoricul tranzacțiilor și în jurnalul de audit.</p>
            </div>
          </div>
        ) : null}
      </Modal>

      <Modal
        isOpen={isInviteModalOpen}
        onClose={() => setIsInviteModalOpen(false)}
        title="Invită un utilizator nou"
        footer={
          <>
            <Button variant="outline" onClick={() => setIsInviteModalOpen(false)}>
              Anulează
            </Button>
            <Button onClick={() => void handleInviteSubmit()} disabled={isSubmitting || inviteState.role_ids.length === 0}>
              {isSubmitting ? "Se trimite..." : "Trimite invitația"}
            </Button>
          </>
        }
      >
        <div className="form-grid">
          <FormField
            label="Nume"
            value={inviteState.name}
            onChange={(event) => setInviteState((current) => ({ ...current, name: event.target.value }))}
          />
          <FormField
            label="Email"
            type="email"
            value={inviteState.email}
            onChange={(event) => setInviteState((current) => ({ ...current, email: event.target.value }))}
          />
          <FormField
            label="Invitația expiră în (ore)"
            type="number"
            value={inviteState.expires_in_hours}
            onChange={(event) =>
              setInviteState((current) => ({
                ...current,
                expires_in_hours: Number(event.target.value),
              }))
            }
          />

          <div className="space-y-2">
            <p className="text-sm font-medium">Roluri</p>
            <div className="space-y-2 rounded-md border p-4">
              {roleOptions.map((role) => (
                <label key={role.value} className="flex items-center gap-3 text-sm">
                  <input
                    type="checkbox"
                    className="h-4 w-4 rounded border-input"
                    checked={inviteState.role_ids.includes(role.value)}
                    onChange={() =>
                      setInviteState((current) => ({
                        ...current,
                        role_ids: toggleSelection(current.role_ids, role.value),
                      }))
                    }
                  />
                  <span>{role.label}</span>
                </label>
              ))}
            </div>
          </div>

          <div className="space-y-2">
            <p className="text-sm font-medium">Filme atribuite</p>
            <div className="admin-scrollbar max-h-64 space-y-2 overflow-y-auto rounded-md border p-4">
              {contentOptions.map((content) => (
                <label key={content.id} className="flex items-center gap-3 text-sm">
                  <input
                    type="checkbox"
                    className="h-4 w-4 rounded border-input"
                    checked={inviteState.assigned_content_ids.includes(content.id)}
                    onChange={() =>
                      setInviteState((current) => ({
                        ...current,
                        assigned_content_ids: toggleSelection(current.assigned_content_ids, content.id),
                      }))
                    }
                  />
                  <span>{content.title}</span>
                  <span className="text-xs text-muted-foreground">/{content.slug}</span>
                </label>
              ))}
              {contentOptions.length === 0 ? (
                <p className="text-sm text-muted-foreground">Nu există filme disponibile pentru asignare.</p>
              ) : null}
            </div>
            <p className="text-xs text-muted-foreground">
              Dacă rolul are permisiunea `content.scope_assigned`, utilizatorul va vedea doar filmele bifate aici.
            </p>
          </div>
        </div>
      </Modal>

      <Modal
        isOpen={isEditModalOpen}
        onClose={() => setIsEditModalOpen(false)}
        title="Editează utilizatorul"
        footer={
          <>
            <Button variant="outline" onClick={() => setIsEditModalOpen(false)}>
              Anulează
            </Button>
            <Button onClick={() => void handleUserSave()} disabled={isSubmitting || editState.role_ids.length === 0}>
              {isSubmitting ? "Se salvează..." : "Salvează utilizatorul"}
            </Button>
          </>
        }
      >
        <div className="form-grid">
          <FormField
            label="Nume"
            value={editState.name}
            onChange={(event) => setEditState((current) => ({ ...current, name: event.target.value }))}
          />
          <FormField
            label="Email"
            type="email"
            value={editState.email}
            onChange={(event) => setEditState((current) => ({ ...current, email: event.target.value }))}
          />
          <div className="grid gap-4 md:grid-cols-2">
            <FormField
              label="Stare"
              type="select"
              value={editState.status}
              onChange={(event) =>
                setEditState((current) => ({
                  ...current,
                  status: event.target.value as "active" | "suspended",
                }))
              }
              options={[
                { label: "Activ", value: "active" },
                { label: "Suspendat", value: "suspended" },
              ]}
            />
            <FormField
              label="Limbă"
              type="select"
              value={editState.preferred_locale}
              onChange={(event) =>
                setEditState((current) => ({
                  ...current,
                  preferred_locale: event.target.value as "en" | "ro" | "ru",
                }))
              }
              options={[
                { label: "Română", value: "ro" },
                { label: "Engleză", value: "en" },
                { label: "Русский", value: "ru" },
              ]}
            />
          </div>

          <FormField
            label="Cont de test Apple (Sandbox)"
            type="toggle"
            checked={editState.is_test_account}
            helperText="Permite creditarea portofelului din cumpărături Apple Sandbox/TestFlight (bani de test). Lasă oprit pentru clienți reali."
            onChange={(event) =>
              setEditState((current) => ({ ...current, is_test_account: (event.target as HTMLInputElement).checked }))
            }
          />

          <div className="space-y-2">
            <p className="text-sm font-medium">Roluri</p>
            <div className="space-y-2 rounded-md border p-4">
              {roleOptions.map((role) => (
                <label key={role.value} className="flex items-center gap-3 text-sm">
                  <input
                    type="checkbox"
                    className="h-4 w-4 rounded border-input"
                    checked={editState.role_ids.includes(role.value)}
                    onChange={() =>
                      setEditState((current) => ({
                        ...current,
                        role_ids: toggleSelection(current.role_ids, role.value),
                      }))
                    }
                  />
                  <span>{role.label}</span>
                </label>
              ))}
            </div>
          </div>

          <div className="space-y-2">
            <p className="text-sm font-medium">Filme atribuite</p>
            <div className="admin-scrollbar max-h-64 space-y-2 overflow-y-auto rounded-md border p-4">
              {contentOptions.map((content) => (
                <label key={content.id} className="flex items-center gap-3 text-sm">
                  <input
                    type="checkbox"
                    className="h-4 w-4 rounded border-input"
                    checked={editState.assigned_content_ids.includes(content.id)}
                    onChange={() =>
                      setEditState((current) => ({
                        ...current,
                        assigned_content_ids: toggleSelection(current.assigned_content_ids, content.id),
                      }))
                    }
                  />
                  <span>{content.title}</span>
                  <span className="text-xs text-muted-foreground">/{content.slug}</span>
                </label>
              ))}
              {contentOptions.length === 0 ? (
                <p className="text-sm text-muted-foreground">Nu există filme disponibile pentru asignare.</p>
              ) : null}
            </div>
            <p className="text-xs text-muted-foreground">
              Pentru rolul Titular, utilizatorul va vedea numai filmele bifate.
            </p>
          </div>
        </div>
      </Modal>
    </div>
  );
}
