import { useEffect, useState } from 'react';
import { ShieldIcon } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { PasswordInput } from './PasswordInput';

/** What the viewer proved: the PIN, or (after "I forgot the PIN") the account password. */
export type PinProof = { pin: string; password?: undefined } | { pin?: undefined; password: string };

interface Props {
  isOpen: boolean;
  title?: string;
  description?: string;
  submitLabel?: string;
  /** Offers "I forgot the PIN" and asks for the account password instead. */
  allowPasswordFallback?: boolean;
  /** Throws to show its message under the field and keep the prompt open. */
  onSubmit: (proof: PinProof) => Promise<void>;
  onCancel: () => void;
}

/**
 * Asks for the parental PIN (4-6 digits). Used to enter a protected profile, to change or
 * delete one, and to unlock a title above the profile's age limit.
 */
export function ParentalPinModal({
  isOpen,
  title,
  description,
  submitLabel,
  allowPasswordFallback = false,
  onSubmit,
  onCancel,
}: Props) {
  const { t } = useLanguage();
  const [pin, setPin] = useState('');
  const [password, setPassword] = useState('');
  const [usePassword, setUsePassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    if (isOpen) {
      setPin('');
      setPassword('');
      setUsePassword(false);
      setError(null);
    }
  }, [isOpen]);

  if (!isOpen) {
    return null;
  }

  async function submit() {
    if (!usePassword && !/^\d{4,6}$/.test(pin)) {
      setError(t('parental.pin_digits'));
      return;
    }
    if (usePassword && password.trim() === '') {
      setError(t('parental.password_required'));
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      await onSubmit(usePassword ? { password } : { pin });
    } catch (submitError) {
      setError(submitError instanceof Error && submitError.message ? submitError.message : t('parental.pin_incorrect'));
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="fixed inset-0 z-[70] flex items-center justify-center bg-black/80 p-4" role="dialog" aria-modal="true">
      <div className="w-full max-w-md rounded-2xl border border-white/10 bg-zinc-950 p-6 shadow-2xl">
        <div className="mb-4 flex items-center gap-3">
          <div className="rounded-full bg-amber-500/20 p-3 text-amber-400">
            <ShieldIcon className="h-5 w-5" />
          </div>
          <h2 className="text-lg font-semibold text-white">{title ?? t('parental.enter_pin_title')}</h2>
        </div>
        <p className="mb-4 text-sm text-white/70">
          {usePassword ? t('parental.password_hint') : description ?? t('parental.enter_pin_description')}
        </p>
        {usePassword ? (
          <PasswordInput
            autoFocus
            value={password}
            onChange={(event) => setPassword(event.target.value)}
            onKeyDown={(event) => {
              if (event.key === 'Enter') void submit();
            }}
            className="w-full rounded-lg border border-white/15 bg-white/5 py-3 pl-4 pr-12 text-white"
            placeholder={t('parental.account_password')}
          />
        ) : (
          <PasswordInput
            autoFocus
            inputMode="numeric"
            pattern="\d*"
            maxLength={6}
            autoComplete="off"
            value={pin}
            onChange={(event) => setPin(event.target.value.replace(/\D/g, ''))}
            onKeyDown={(event) => {
              if (event.key === 'Enter') void submit();
            }}
            className="w-full rounded-lg border border-white/15 bg-white/5 py-3 pl-12 text-center text-2xl tracking-[0.5em] text-white"
            placeholder="••••"
          />
        )}
        {error && <div className="mt-2 text-sm text-red-400">{error}</div>}
        {allowPasswordFallback && (
          <button
            type="button"
            onClick={() => {
              setUsePassword((value) => !value);
              setError(null);
            }}
            className="mt-3 text-sm text-white/60 underline-offset-4 hover:text-white hover:underline"
          >
            {usePassword ? t('parental.use_pin') : t('parental.forgot_pin')}
          </button>
        )}
        <div className="mt-6 flex justify-end gap-2">
          <button type="button" onClick={onCancel} className="rounded-lg px-4 py-2 text-white/70 hover:bg-white/5">
            {t('common.cancel')}
          </button>
          <button
            type="button"
            onClick={() => void submit()}
            disabled={submitting}
            className="rounded-lg bg-amber-500 px-4 py-2 font-medium text-black hover:bg-amber-400 disabled:opacity-50"
          >
            {submitLabel ?? t('parental.continue')}
          </button>
        </div>
      </div>
    </div>
  );
}
