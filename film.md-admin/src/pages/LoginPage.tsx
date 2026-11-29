import React, { useState } from "react";
import { FilmIcon, MailIcon, ShieldCheckIcon } from "lucide-react";
import { useAdmin } from "../hooks/useAdmin";
import { adminApi, ApiRequestError, LoginChallenge } from "../lib/api";
import { Button } from "../components/ui/button";
import { Input } from "../components/ui/input";
import authBackground from "../assets/auth_bg.png";

type Step = "credentials" | "email_code" | "change_password" | "reset";

function errorText(error: unknown, fallback: string): string {
  const apiError = error as ApiRequestError;
  const firstFieldError = apiError?.errors ? Object.values(apiError.errors).flat()[0] : undefined;
  if (apiError?.status === 429) {
    return "Prea multe încercări. Așteaptă câteva minute și încearcă din nou.";
  }
  return firstFieldError ?? (error instanceof Error ? error.message : fallback);
}

export function LoginPage() {
  const { login, verifyLoginCode, resendLoginCode, changePasswordOnLogin, authError, isAuthLoading } = useAdmin();
  const [step, setStep] = useState<Step>("credentials");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [challenge, setChallenge] = useState<LoginChallenge | null>(null);
  const [code, setCode] = useState("");
  const [newPassword, setNewPassword] = useState("");
  const [newPasswordConfirmation, setNewPasswordConfirmation] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const [isBusy, setIsBusy] = useState(false);

  // Password reset by emailed code.
  const [resetCodeSent, setResetCodeSent] = useState(false);
  const [resetCode, setResetCode] = useState("");

  const isLoading = isBusy || isAuthLoading;

  function goTo(nextStep: Step) {
    setStep(nextStep);
    setError(null);
    setInfo(null);
  }

  function handleChallenge(next: LoginChallenge | null) {
    if (next === null) {
      return;
    }
    setChallenge(next);
    setCode("");
    goTo(next.next_step);
    if (next.next_step === "change_password") {
      setInfo("Din motive de securitate trebuie să îți alegi o parolă nouă înainte de a continua.");
    }
  }

  async function run(action: () => Promise<void>, fallback: string) {
    setError(null);
    setIsBusy(true);
    try {
      await action();
    } catch (caught) {
      setError(errorText(caught, fallback));
    } finally {
      setIsBusy(false);
    }
  }

  async function handleCredentials(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    await run(async () => handleChallenge(await login(email, password)), "Autentificarea a eșuat.");
  }

  async function handleCode(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!challenge) return;
    await run(async () => handleChallenge(await verifyLoginCode(challenge.challenge_token, code)), "Codul nu a putut fi verificat.");
  }

  async function handleResend() {
    if (!challenge) return;
    await run(async () => {
      setChallenge(await resendLoginCode(challenge.challenge_token));
      setCode("");
      setInfo("Am trimis un cod nou.");
    }, "Nu am putut retrimite codul.");
  }

  async function handleNewPassword(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!challenge) return;
    if (newPassword !== newPasswordConfirmation) {
      setError("Parolele nu coincid.");
      return;
    }
    await run(
      () => changePasswordOnLogin(challenge.challenge_token, newPassword, newPasswordConfirmation),
      "Parola nu a putut fi schimbată.",
    );
  }

  async function handlePasswordReset(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    await run(async () => {
      if (!resetCodeSent) {
        const response = await adminApi.forgotPassword(email);
        setResetCodeSent(true);
        setInfo(response.message);
        return;
      }
      if (newPassword !== newPasswordConfirmation) {
        throw new Error("Parolele nu coincid.");
      }
      const response = await adminApi.resetPassword(email, resetCode, newPassword, newPasswordConfirmation);
      setResetCodeSent(false);
      setResetCode("");
      setPassword("");
      setNewPassword("");
      setNewPasswordConfirmation("");
      goTo("credentials");
      setInfo(response.message);
    }, "Nu am putut reseta parola.");
  }

  function backToLogin() {
    setChallenge(null);
    setCode("");
    setResetCodeSent(false);
    setResetCode("");
    setNewPassword("");
    setNewPasswordConfirmation("");
    goTo("credentials");
  }

  const title = {
    credentials: "Autentificare admin",
    email_code: "Verifică emailul",
    change_password: "Alege o parolă nouă",
    reset: "Resetează parola",
  }[step];

  const passwordHint = "Minimum 12 caractere, cu litere mari și mici, cifre și simboluri.";

  const shownError = error ?? (step === "credentials" ? authError : null);

  return (
    <div className="grid min-h-screen bg-background lg:grid-cols-2">
      <div
        className="relative hidden overflow-hidden border-r bg-slate-950 bg-cover bg-left lg:flex lg:flex-col"
        style={{ backgroundImage: `url(${authBackground})` }}
      >
        <div className="absolute inset-0 bg-gradient-to-r from-black/45 via-black/20 to-black/45" />
        <div className="relative z-10 flex items-center justify-between px-10 py-8 text-white">
          <div className="flex items-center gap-3">
            <div className="flex h-8 w-8 items-center justify-center rounded-md border border-white/25 bg-white/10 backdrop-blur">
              <FilmIcon className="h-4 w-4" />
            </div>
            <span className="text-sm font-semibold">filmoteca.md</span>
          </div>
          <Button variant="ghost" size="sm" className="text-white hover:bg-white/10 hover:text-white">
            Autentificare
          </Button>
        </div>
      </div>

      <div className="flex items-center justify-center px-6 py-10">
        <div className="w-full max-w-sm space-y-6">
          <div className="flex items-center justify-between lg:hidden">
          <div className="flex items-center gap-3">
              <div className="flex h-8 w-8 items-center justify-center rounded-md border">
                <FilmIcon className="h-4 w-4" />
              </div>
              <span className="text-sm font-semibold">filmoteca.md</span>
            </div>
            <Button variant="ghost" size="sm">
              Autentificare
            </Button>
          </div>

          <div className="space-y-2 text-center">
            <h1 className="text-3xl font-semibold tracking-tight">
              {title}
            </h1>
          </div>

          {step === "credentials" ? (
            <form onSubmit={handleCredentials} className="space-y-4">
              <Input type="email" value={email} onChange={(event) => setEmail(event.target.value)} placeholder="name@example.com" autoComplete="username" required />
              <Input type="password" value={password} onChange={(event) => setPassword(event.target.value)} placeholder="Parolă" autoComplete="current-password" required />
              <Button type="submit" className="w-full" disabled={isLoading}>
                {isLoading ? "Se autentifică..." : "Intră cu email"}
              </Button>
              <button type="button" className="w-full text-sm text-muted-foreground transition-colors hover:text-foreground" onClick={() => goTo("reset")}>
                Ai uitat parola?
              </button>
            </form>
          ) : null}

          {step === "email_code" && challenge ? (
            <form onSubmit={handleCode} className="space-y-4">
              <div className="flex items-start gap-3 rounded-md border bg-muted/40 px-3 py-3 text-sm">
                <MailIcon className="mt-0.5 h-4 w-4 shrink-0" />
                <span>
                  Am trimis un cod din 6 cifre la <strong>{challenge.email}</strong>. Introdu-l mai jos pentru a finaliza autentificarea.
                </span>
              </div>
              <Input
                value={code}
                onChange={(event) => setCode(event.target.value.replace(/\D/g, "").slice(0, 6))}
                placeholder="000000"
                inputMode="numeric"
                autoComplete="one-time-code"
                className="text-center font-mono text-2xl tracking-[0.4em]"
                autoFocus
                required
              />
              <Button type="submit" className="w-full" disabled={isLoading || code.length !== 6}>
                {isLoading ? "Se verifică..." : "Confirmă codul"}
              </Button>
              <div className="flex justify-between text-sm text-muted-foreground">
                <button type="button" className="hover:text-foreground" onClick={backToLogin}>Înapoi</button>
                <button type="button" className="hover:text-foreground" onClick={() => void handleResend()} disabled={isLoading}>Retrimite codul</button>
              </div>
            </form>
          ) : null}

          {step === "change_password" && challenge ? (
            <form onSubmit={handleNewPassword} className="space-y-4">
              <div className="flex items-start gap-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-3 text-sm text-amber-800">
                <ShieldCheckIcon className="mt-0.5 h-4 w-4 shrink-0" />
                <span>Parola veche nu mai poate fi folosită. Alege una nouă, pe care nu o mai folosești în altă parte.</span>
              </div>
              <Input type="password" value={newPassword} onChange={(event) => setNewPassword(event.target.value)} placeholder="Parolă nouă" autoComplete="new-password" autoFocus required />
              <Input type="password" value={newPasswordConfirmation} onChange={(event) => setNewPasswordConfirmation(event.target.value)} placeholder="Confirmă parola nouă" autoComplete="new-password" required />
              <p className="text-xs text-muted-foreground">{passwordHint}</p>
              <Button type="submit" className="w-full" disabled={isLoading}>
                {isLoading ? "Se salvează..." : "Salvează parola și intră"}
              </Button>
            </form>
          ) : null}

          {step === "reset" ? (
            <form onSubmit={handlePasswordReset} className="space-y-4">
              <Input type="email" value={email} onChange={(event) => setEmail(event.target.value)} placeholder="name@example.com" disabled={resetCodeSent} required />
              {resetCodeSent ? (
                <>
                  <Input
                    value={resetCode}
                    onChange={(event) => setResetCode(event.target.value.replace(/\D/g, "").slice(0, 6))}
                    placeholder="Cod din email"
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    className="text-center font-mono text-xl tracking-[0.3em]"
                    required
                  />
                  <Input type="password" value={newPassword} onChange={(event) => setNewPassword(event.target.value)} placeholder="Parolă nouă" autoComplete="new-password" required />
                  <Input type="password" value={newPasswordConfirmation} onChange={(event) => setNewPasswordConfirmation(event.target.value)} placeholder="Confirmă parola nouă" autoComplete="new-password" required />
                  <p className="text-xs text-muted-foreground">{passwordHint}</p>
                </>
              ) : null}
              <Button type="submit" className="w-full" disabled={isLoading || (resetCodeSent && resetCode.length !== 6)}>
                {isLoading ? "Se trimite..." : resetCodeSent ? "Schimbă parola" : "Trimite codul de resetare"}
              </Button>
              <button type="button" className="w-full text-sm text-muted-foreground transition-colors hover:text-foreground" onClick={backToLogin}>
                Înapoi la autentificare
              </button>
            </form>
          ) : null}

          {shownError ? (
            <div className="rounded-md border border-destructive/20 bg-destructive/5 px-3 py-2 text-sm text-destructive">{shownError}</div>
          ) : null}

          {info ? (
            <div className="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{info}</div>
          ) : null}
        </div>
      </div>
    </div>
  );
}
