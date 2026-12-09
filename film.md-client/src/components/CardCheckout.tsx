import { useEffect, useId, useRef, useState } from 'react';
import { CheckCircle2Icon, CreditCardIcon, Loader2Icon, RefreshCwIcon } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import {
  API_URL,
  authorizeStorefrontSavedCard,
  fetchStorefrontWalletTopUp,
  submitStorefrontCardResult,
  type CardBrowserInfo,
  type StorefrontTopUpPayload,
} from '../lib/session';
import { savedCardLabel } from '../lib/savedCards';

/** Minimal surface of the CyberSource Unified Checkout v1 library (window.VAS). */
interface UnifiedCheckoutClient {
  on(event: 'error', handler: (error: { source?: string; code?: string; message?: string }) => void): void;
  createCheckout(options: { autoProcessing: boolean }): Promise<UnifiedCheckoutCheckout>;
  destroy(): void;
}

interface UnifiedCheckoutCheckout {
  mount(target: string | { paymentSelection: string; paymentScreen: string }): Promise<string>;
  destroy(): void;
}

declare global {
  interface Window {
    VAS?: { UnifiedCheckout(sessionJwt: string): Promise<UnifiedCheckoutClient> };
  }
}

const POLL_INTERVAL_MS = 3000;
/** Cardinal's device data collection usually answers in 1–3 s; the payment goes on without it after this. */
const DEVICE_COLLECTION_TIMEOUT_MS = 10000;

type CardSession = NonNullable<StorefrontTopUpPayload['card_session']>;

/** Identifies one form / step, so a new one from the server replaces the one on screen. */
function sessionKey(session: CardSession | null | undefined): string {
  if (!session) {
    return '';
  }
  return `${session.stage ?? 'pay'}:${session.session_jwt ?? ''}:${session.token?.step ?? ''}:${session.token?.access_token ?? ''}`;
}

function browserInfo(): CardBrowserInfo {
  return {
    language: navigator.language || 'ro-RO',
    color_depth: window.screen.colorDepth || 24,
    screen_height: window.screen.height || 800,
    screen_width: window.screen.width || 1280,
    time_difference: new Date().getTimezoneOffset(),
    java_enabled: false,
  };
}

function isCardinalOrigin(origin: string): boolean {
  try {
    return new URL(origin).hostname.endsWith('.cardinalcommerce.com');
  } catch {
    return false;
  }
}

const apiOrigin = (() => {
  try {
    return new URL(API_URL).origin;
  } catch {
    return window.location.origin;
  }
})();

/** Posts the JWT to a Cardinal page loaded in the named iframe (device collection or the challenge). */
function postToFrame(url: string, accessToken: string, target: string) {
  const form = document.createElement('form');
  form.method = 'POST';
  form.action = url;
  form.target = target;
  form.style.display = 'none';
  const input = document.createElement('input');
  input.type = 'hidden';
  input.name = 'JWT';
  input.value = accessToken;
  form.appendChild(input);
  document.body.appendChild(form);
  form.submit();
  form.remove();
}
const scriptLoads = new Map<string, Promise<void>>();

/** Loads the library from the URL and SRI hash the server read from the session (never hard-coded). */
function loadLibrary(src: string, integrity: string | null): Promise<void> {
  const cached = scriptLoads.get(src);
  if (cached) {
    return cached;
  }

  const promise = new Promise<void>((resolve, reject) => {
    const script = document.createElement('script');
    script.src = src;
    if (integrity) {
      script.integrity = integrity;
    }
    script.crossOrigin = 'anonymous';
    script.async = true;
    script.onload = () => resolve();
    script.onerror = () => {
      scriptLoads.delete(src);
      script.remove();
      reject(new Error('library'));
    };
    document.head.appendChild(script);
  });

  scriptLoads.set(src, promise);

  return promise;
}

interface CardCheckoutProps {
  topUp: StorefrontTopUpPayload;
  onPaid: (topUp: StorefrontTopUpPayload) => void;
  onRetry: () => void;
}

type Phase = 'loading' | 'form' | 'challenge' | 'confirming' | 'paid' | 'failed';

/**
 * Victoriabank card form (CyberSource Unified Checkout) embedded in our page — no redirect,
 * 3-D Secure challenge in an iframe (bank rule R13). The browser only forwards the signed
 * result; the server decides whether the payment counts (R9).
 */
export function CardCheckout({ topUp: initialTopUp, onPaid, onRetry }: CardCheckoutProps) {
  const { t } = useLanguage();
  const baseId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
  const selectionId = `uc-buttons-${baseId}`;
  const screenId = `uc-screen-${baseId}`;
  const ddcFrame = `cardinal-ddc-${baseId}`;
  const challengeFrame = `cardinal-challenge-${baseId}`;
  const [phase, setPhase] = useState<Phase>('loading');
  const [topUp, setTopUp] = useState(initialTopUp);
  // Card form session (none when a saved card is charged by the server).
  const [session, setSession] = useState(initialTopUp.card_session ?? null);
  const [message, setMessage] = useState<string | null>(null);
  const paidReported = useRef(false);
  const tRef = useRef(t);
  tRef.current = t;

  useEffect(() => {
    const t = tRef.current;
    let cancelled = false;
    let client: UnifiedCheckoutClient | null = null;
    let checkout: UnifiedCheckoutCheckout | null = null;

    if (session?.stage === 'token_3ds') {
      // A saved card is paid from the server: no Unified Checkout form (and no CVV).
      return undefined;
    }

    if (!session) {
      // Saved card: charged by the server already (no form, no CVV). Follow the result.
      if (initialTopUp.status === 'processing' || initialTopUp.status === 'pending') {
        setPhase('confirming');
      }
      return undefined;
    }

    if (!session.session_jwt || !session.client_library) {
      setPhase('failed');
      setMessage(t('wallet.card_session_missing'));
      return undefined;
    }

    const sessionJwt = session.session_jwt;

    (async () => {
      try {
        await loadLibrary(session.client_library as string, session.client_library_integrity);
        if (cancelled || !window.VAS) {
          return;
        }

        client = await window.VAS.UnifiedCheckout(sessionJwt);
        client.on('error', (error) => console.warn('Unified Checkout', error.source, error.code));
        checkout = await client.createCheckout({ autoProcessing: true });
        if (cancelled) {
          return;
        }

        setPhase('form');
        const resultJwt = await checkout.mount({ paymentSelection: `#${selectionId}`, paymentScreen: `#${screenId}` });
        if (cancelled) {
          return;
        }

        setPhase('confirming');
        const response = await submitStorefrontCardResult(initialTopUp.id, resultJwt);
        if (cancelled) {
          return;
        }
        setTopUp(response.top_up);
        const next = response.top_up.card_session;
        if (next && sessionKey(next) !== sessionKey(session) && response.top_up.status === 'processing') {
          // The card is saved: go on with the payment with its token.
          setPhase('loading');
          setSession(next);
        }
      } catch (error) {
        if (cancelled) {
          return;
        }
        const reason = (error as { reason?: string })?.reason;
        // A declined / failed 3-D Secure card can be retried with a new session.
        setPhase('failed');
        setMessage(reason === 'COMPLETE_AUTHENTICATION_FAILED' ? t('wallet.card_3ds_failed') : t('wallet.card_failed'));
      }
    })();

    return () => {
      cancelled = true;
      checkout?.destroy();
      client?.destroy();
    };
  }, [initialTopUp.id, initialTopUp.status, session, screenId, selectionId]);

  // Saved card, step 1: Cardinal device data collection in a hidden iframe, then the server authorizes.
  useEffect(() => {
    const t = tRef.current;
    if (session?.stage !== 'token_3ds' || session.token?.step !== 'device') {
      return undefined;
    }

    const token = session.token;
    let finished = false;
    let cancelled = false;

    const authorize = () => {
      if (finished) {
        return;
      }
      finished = true;
      window.removeEventListener('message', onMessage);
      window.clearTimeout(timer);
      setPhase('confirming');
      authorizeStorefrontSavedCard(initialTopUp.id, browserInfo())
        .then((response) => {
          if (cancelled) {
            return;
          }
          setTopUp(response.top_up);
          const next = response.top_up.card_session;
          if (next?.stage === 'token_3ds' && next.token?.step === 'challenge') {
            setSession(next);
            setPhase('challenge');
          }
        })
        .catch(() => {
          if (!cancelled) {
            setPhase('failed');
            setMessage(t('wallet.card_failed'));
          }
        });
    };

    const onMessage = (event: MessageEvent) => {
      if (!isCardinalOrigin(event.origin)) {
        return;
      }
      authorize();
    };

    window.addEventListener('message', onMessage);
    const timer = window.setTimeout(authorize, DEVICE_COLLECTION_TIMEOUT_MS);

    if (token.ddc_url && token.access_token) {
      setPhase('loading');
      postToFrame(token.ddc_url, token.access_token, ddcFrame);
    } else {
      authorize();
    }

    return () => {
      cancelled = true;
      window.removeEventListener('message', onMessage);
      window.clearTimeout(timer);
    };
  }, [ddcFrame, initialTopUp.id, session]);

  // Saved card, step 2 (only when the issuer asks): the 3-D Secure challenge in our iframe.
  useEffect(() => {
    if (session?.stage !== 'token_3ds' || session.token?.step !== 'challenge' || phase !== 'challenge') {
      return undefined;
    }

    const token = session.token;
    if (token.step_up_url && token.access_token) {
      postToFrame(token.step_up_url, token.access_token, challengeFrame);
    }

    // The return page (our API) says the issuer is done; the server already validated the payment.
    const onMessage = (event: MessageEvent) => {
      if (event.origin !== apiOrigin || (event.data as { source?: string })?.source !== 'filmoteca-3ds') {
        return;
      }
      setPhase('confirming');
      fetchStorefrontWalletTopUp(initialTopUp.id)
        .then((response) => setTopUp(response.top_up))
        .catch(() => undefined);
    };

    window.addEventListener('message', onMessage);

    return () => window.removeEventListener('message', onMessage);
    // Depends on "in the challenge or not" (not on every phase): the form is posted once, on entering it.
  }, [challengeFrame, initialTopUp.id, session, phase === 'challenge']);

  // The server may still be confirming (gateway not searchable yet): poll until it decides.
  useEffect(() => {
    if (topUp.status === 'paid') {
      setPhase('paid');
      if (!paidReported.current) {
        paidReported.current = true;
        onPaid(topUp);
      }
      return undefined;
    }

    if (topUp.status === 'failed' || topUp.status === 'canceled' || topUp.status === 'refunded') {
      setPhase('failed');
      setMessage(t('wallet.card_failed'));
      return undefined;
    }

    // During a challenge too: the result is known even if the return page could not message us.
    if (phase !== 'confirming' && phase !== 'challenge') {
      return undefined;
    }

    const timer = window.setInterval(() => {
      fetchStorefrontWalletTopUp(topUp.id)
        .then((response) => {
          setTopUp(response.top_up);
          const next = response.top_up.card_session;
          if (next && sessionKey(next) !== sessionKey(session) && response.top_up.status === 'processing') {
            setPhase(next.stage === 'token_3ds' && next.token?.step === 'challenge' ? 'challenge' : 'loading');
            setSession(next);
          }
        })
        .catch(() => undefined);
    }, POLL_INTERVAL_MS);

    return () => window.clearInterval(timer);
  }, [onPaid, phase, session, t, topUp]);

  if (phase === 'paid') {
    return (
      <div className="rounded-2xl border border-accentGreen/30 bg-accentGreen/10 p-6 text-center">
        <CheckCircle2Icon className="mx-auto mb-3 h-12 w-12 text-accentGreen" />
        <p className="text-lg font-semibold text-white">{t('wallet.card_paid')}</p>
        <p className="mt-1 text-sm text-gray-300">
          {topUp.currency} {Number(topUp.amount).toFixed(2)}
        </p>
      </div>
    );
  }

  if (phase === 'failed') {
    return (
      <div className="rounded-2xl border border-white/10 bg-black/20 p-6 text-center">
        <p className="font-semibold text-white">{message ?? t('wallet.card_failed')}</p>
        <button
          type="button"
          onClick={onRetry}
          className="mt-4 inline-flex items-center gap-2 rounded-xl bg-white px-5 py-3 font-bold text-background transition hover:bg-gray-200"
        >
          <RefreshCwIcon className="h-4 w-4" />
          {t('wallet.card_try_again')}
        </button>
      </div>
    );
  }

  const stage = session?.stage ?? 'pay';
  const savedCard = session?.saved_card ?? null;

  return (
    <div className="rounded-2xl border border-white/10 bg-surfaceHover/60 p-5">
      <p className="mb-4 text-center text-2xl font-bold text-white">
        {topUp.currency} {Number(topUp.amount).toFixed(2)}
      </p>

      {stage === 'add_card' ? (
        // Top-ups opened before the one-request flow: 0.00 verification first.
        <>
          <p className="mb-3 text-center text-xs font-semibold uppercase tracking-wide text-gray-400">{t('wallet.card_step_save')}</p>
          <p className="mb-4 rounded-lg border border-white/10 bg-black/20 px-4 py-3 text-sm text-gray-300">{t('wallet.card_save_notice')}</p>
        </>
      ) : session?.flow === 'add_card' && stage === 'pay' ? (
        <p className="mb-4 rounded-lg border border-white/10 bg-black/20 px-4 py-3 text-sm text-gray-300">{t('wallet.card_save_with_payment')}</p>
      ) : savedCard ? (
        <p className="mb-4 flex items-center justify-center gap-2 text-sm text-gray-300">
          <CreditCardIcon className="h-4 w-4" />
          {t('wallet.card_paying_with', { card: savedCardLabel(savedCard) })}
        </p>
      ) : null}

      {phase !== 'form' && phase !== 'challenge' ? (
        <div className="flex items-center justify-center gap-2 py-6 text-sm text-gray-300">
          <Loader2Icon className="h-4 w-4 animate-spin" />
          <span>
            {phase === 'confirming'
              ? t('wallet.card_confirming')
              : stage === 'token_3ds'
                ? t('wallet.card_preparing_3ds')
                : t('wallet.card_loading')}
          </span>
        </div>
      ) : null}

      {stage === 'token_3ds' ? (
        <>
          {/* Cardinal device data collection: invisible, needed by the issuer for 3-D Secure. */}
          <iframe name={ddcFrame} title="3-D Secure" className="hidden" width="1" height="1" />
          {phase === 'challenge' ? (
            <>
              <p className="mb-3 text-center text-sm text-gray-300">{t('wallet.card_3ds_challenge')}</p>
              <iframe
                name={challengeFrame}
                title="3-D Secure"
                className="mx-auto block w-full max-w-[400px] rounded-xl bg-white"
                style={{ height: 420 }}
              />
            </>
          ) : null}
        </>
      ) : null}

      {/* Unified Checkout renders its iframes here (embedded mode, no redirect). */}
      <div id={selectionId} className={phase === 'confirming' ? 'hidden' : ''} />
      {/* No background of our own: the iframe uses the Look & feel published in Business Center. */}
      <div id={screenId} className={`mt-3 overflow-hidden rounded-xl ${phase === 'confirming' ? 'hidden' : ''}`} />

      <p className="mt-4 text-center text-xs text-gray-400">{t('wallet.card_secure_notice')}</p>
    </div>
  );
}
