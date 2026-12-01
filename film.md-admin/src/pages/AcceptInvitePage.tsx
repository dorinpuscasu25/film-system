import React, { useEffect, useState } from "react";
import { FilmIcon } from "lucide-react";
import { useSearchParams } from "react-router-dom";
import { useAdmin } from "../hooks/useAdmin";
import { adminApi, ApiRequestError } from "../lib/api";
import { AdminInvitation } from "../types";
import { Button } from "../components/ui/button";
import { Input } from "../components/ui/input";
import authBackground from "../assets/auth_bg.png";

function errorText(error: unknown, fallback: string): string {
  const apiError = error as ApiRequestError;
  const firstFieldError = apiError?.errors ? Object.values(apiError.errors).flat()[0] : undefined;
  if (apiError?.status === 429) {
    return "Prea multe încercări. Așteaptă câteva minute și încearcă din nou.";
  }
  return firstFieldError ?? (error instanceof Error ? error.message : fallback);
}

/**
 * Landing page of the invitation email (/accept-invite?token=...): the invited person
 * picks a name and a password, and admins are signed in straight away.
 */
export function AcceptInvitePage() {
  const { acceptInvitation } = useAdmin();
  const [searchParams] = useSearchParams();
  const token = searchParams.get("token") ?? "";

  const [invitation, setInvitation] = useState<AdminInvitation | null>(null);
  const [isLoadingInvite, setIsLoadingInvite] = useState(true);
  const [inviteError, setInviteError] = useState<string | null>(null);
  const [name, setName] = useState("");
  const [password, setPassword] = useState("");
  const [passwordConfirmation, setPasswordConfirmation] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [isBusy, setIsBusy] = useState(false);
  const [doneForClient, setDoneForClient] = useState(false);

  useEffect(() => {
    let cancelled = false;

    if (!token) {
      setInviteError("Linkul de invitație nu este complet. Deschide din nou linkul din email.");
      setIsLoadingInvite(false);
      return;
    }

    adminApi
      .showInvitation(token)
      .then((response) => {
        if (cancelled) return;
        setInvitation(response.invitation);
        setName(response.invitation.name ?? "");
      })
      .catch((caught) => {
        if (cancelled) return;
        const status = (caught as ApiRequestError)?.status;
        setInviteError(
          status === 404
            ? "Invitația a expirat, a fost deja folosită sau a fost anulată. Cere administratorului o invitație nouă."
            : errorText(caught, "Nu am putut încărca invitația."),
        );
      })
      .finally(() => {
        if (!cancelled) setIsLoadingInvite(false);
      });

    return () => {
      cancelled = true;
    };
  }, [token]);

  async function handleSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    if (password !== passwordConfirmation) {
      setError("Parolele nu coincid.");
      return;
    }
    setIsBusy(true);
    try {
      const app = await acceptInvitation(token, name.trim(), password, passwordConfirmation);
      if (app === "client") {
        setDoneForClient(true);
      }
    } catch (caught) {
      setError(errorText(caught, "Nu am putut accepta invitația."));
    } finally {
      setIsBusy(false);
    }
  }

  return (
    <div className="grid min-h-screen bg-background lg:grid-cols-2">
      <div
        className="relative hidden overflow-hidden border-r bg-slate-950 bg-cover bg-left lg:flex lg:flex-col"
        style={{ backgroundImage: `url(${authBackground})` }}
      >
        <div className="absolute inset-0 bg-gradient-to-r from-black/45 via-black/20 to-black/45" />
        <div className="relative z-10 flex items-center gap-3 px-10 py-8 text-white">
          <div className="flex h-8 w-8 items-center justify-center rounded-md border border-white/25 bg-white/10 backdrop-blur">
            <FilmIcon className="h-4 w-4" />
          </div>
          <span className="text-sm font-semibold">filmoteca.md</span>
        </div>
      </div>

      <div className="flex items-center justify-center px-6 py-10">
        <div className="w-full max-w-sm space-y-6">
          <div className="space-y-2 text-center">
            <h1 className="text-3xl font-semibold tracking-tight">Acceptă invitația</h1>
            {invitation ? (
              <p className="text-sm text-muted-foreground">
                Cont pentru <span className="font-medium text-foreground">{invitation.email}</span>
                {invitation.role_names.length > 0 ? ` · ${invitation.role_names.join(", ")}` : null}
              </p>
            ) : null}
          </div>

          {isLoadingInvite ? <p className="text-center text-sm text-muted-foreground">Se verifică invitația...</p> : null}

          {inviteError ? (
            <div className="space-y-4">
              <p className="rounded-md border border-destructive/30 bg-destructive/10 px-3 py-2 text-sm text-destructive">{inviteError}</p>
              <Button asChild variant="outline" className="w-full">
                <a href="/login">Mergi la autentificare</a>
              </Button>
            </div>
          ) : null}

          {doneForClient ? (
            <p className="rounded-md border px-3 py-2 text-sm text-muted-foreground">
              Contul a fost creat. Te poți autentifica pe filmoteca.md cu emailul și parola aleasă.
            </p>
          ) : null}

          {invitation && !doneForClient ? (
            <form onSubmit={handleSubmit} className="space-y-4">
              <Input value={name} onChange={(event) => setName(event.target.value)} placeholder="Nume" autoComplete="name" required />
              <input type="email" value={invitation.email} autoComplete="username" readOnly hidden />
              <Input
                type="password"
                value={password}
                onChange={(event) => setPassword(event.target.value)}
                placeholder="Parolă nouă"
                autoComplete="new-password"
                required
              />
              <Input
                type="password"
                value={passwordConfirmation}
                onChange={(event) => setPasswordConfirmation(event.target.value)}
                placeholder="Confirmă parola"
                autoComplete="new-password"
                required
              />
              <p className="text-xs text-muted-foreground">Minimum 12 caractere, cu litere mari și mici, cifre și simboluri.</p>
              {error ? <p className="text-sm text-destructive">{error}</p> : null}
              <Button type="submit" className="w-full" disabled={isBusy}>
                {isBusy ? "Se creează contul..." : "Creează contul"}
              </Button>
            </form>
          ) : null}
        </div>
      </div>
    </div>
  );
}
