import React, { useEffect, useRef, useState } from "react";
import { useParams, useNavigate, useSearchParams } from "react-router-dom";
import { useAuth } from "../contexts/AuthContext";
import { useLanguage } from "../contexts/LanguageContext";
import { VideoPlayer } from "../components/VideoPlayer";
import { ParentalPinModal } from "../components/ParentalPinModal";
import { getContentDetail } from "../lib/storefront";
import {
  fetchStorefrontPlayback,
  isPinRequiredError,
  pinRequiredProfileId,
  RequestErrorWithPayload,
  unlockStorefrontProfile,
  startStorefrontPlaybackSession,
  updateStorefrontWatchProgress,
} from "../lib/session";
import { Movie } from "../types";
import { formatCompactDuration } from "../lib/time";

export function PlayerPage() {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const { isAuthenticated, openAuthModal, isLoading: isAuthLoading, activeProfile } = useAuth();
  const { currentLanguage, t } = useLanguage();
  const [movie, setMovie] = useState<Movie | null>(null);
  const [playbackUrl, setPlaybackUrl] = useState<string | null>(null);
  const [embedUrl, setEmbedUrl] = useState<string | null>(null);
  const [playbackQuality, setPlaybackQuality] = useState<string | null>(null);
  const [playbackContentId, setPlaybackContentId] = useState<number | null>(null);
  const [playbackDrm, setPlaybackDrm] = useState<{
    policy?: string | null;
    servers?: Record<string, string>;
    headers?: Record<string, string>;
    clear_keys?: Record<string, string>;
  } | null>(null);
  const [episodeTitle, setEpisodeTitle] = useState<string | null>(null);
  const [sessionToken, setSessionToken] = useState<string | null>(null);
  const [contentFormatId, setContentFormatId] = useState<number | null>(null);
  const [currentEpisodeId, setCurrentEpisodeId] = useState<string | null>(null);
  const [initialPositionSeconds, setInitialPositionSeconds] = useState(0);
  const [premiereLock, setPremiereLock] = useState<{
    title: string;
    startsAt: string;
    endsAt?: string | null;
    message?: string;
  } | null>(null);
  const playbackLease = useRef({ playing: false, verifiedAt: Date.now() });
  const [accessExpiresAt, setAccessExpiresAt] = useState<string | null>(null);
  const [playbackError, setPlaybackError] = useState<string | null>(null);
  const [subtitles, setSubtitles] = useState<Array<{
    id: number;
    locale: string;
    label: string;
    url: string;
    is_default: boolean;
  }>>([]);
  const [isLoading, setIsLoading] = useState(true);
  /** Profile whose PIN unlocks this title (above its age limit); set while the prompt is open. */
  const [pinProfileId, setPinProfileId] = useState<string | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const episodeId = searchParams.get("episode") ?? undefined;

  useEffect(() => {
    if (!id || isAuthLoading) {
      return;
    }

    if (!isAuthenticated) {
      openAuthModal();
      navigate(`/movie/${id}`);
      return;
    }

    const contentIdentifier = id;
    let active = true;
    async function loadMovie() {
      setIsLoading(true);

      try {
        const [detail, playback] = await Promise.all([
          getContentDetail(currentLanguage.code, contentIdentifier).then((detail) => { if (active) setMovie(detail); return detail; }),
          fetchStorefrontPlayback(contentIdentifier, {
            locale: currentLanguage.code,
            episodeId,
            accountProfileId: activeProfile?.id ?? null,
          }),
        ]);

        if (!active) {
          return;
        }

        setPremiereLock(null);
        setPlaybackError(null);
        setMovie(detail);
        const numericContentId = Number(playback.content.id);
        setPlaybackContentId(Number.isFinite(numericContentId) ? numericContentId : null);
        // Prefer the resolved HLS playlist so playback stays in our own player
        // (ads, subtitles, quality); the iframe embed is the fallback.
        setPlaybackUrl(playback.playback.hls_url ?? playback.playback.url);
        setEmbedUrl(playback.playback.embed_url ?? null);
        setPlaybackQuality(playback.playback.quality ?? null);
        setPlaybackDrm(playback.playback.drm ?? null);
        setEpisodeTitle(playback.episode?.title ?? null);
        setSessionToken(playback.playback.session_token ?? null);
        setAccessExpiresAt(playback.playback.expires_at ?? null);
        setContentFormatId(playback.playback.content_format_id ?? null);
        setCurrentEpisodeId(playback.episode?.id ?? episodeId ?? null);
        setInitialPositionSeconds(playback.continue_watching?.position_seconds ?? 0);
        setSubtitles(playback.subtitles ?? []);

        if (!playback.playback.session_token) {
          const session = await startStorefrontPlaybackSession(contentIdentifier, {
            content_format_id: playback.playback.content_format_id ?? null,
            account_profile_id: activeProfile?.id ?? null,
            device_type: "web",
            country_code: playback.playback.country_code ?? null,
          });

          if (active) {
            setSessionToken(session.session.token);
          }
        }
      } catch (error) {
        if (!active) {
          return;
        }

        const requestError = error as RequestErrorWithPayload;
        if (isPinRequiredError(requestError)) {
          setPinProfileId(pinRequiredProfileId(requestError) ?? activeProfile?.id ?? "");
          return;
        }
        const premiereEvent = requestError.payload?.premiere_event as
          | { title?: string; starts_at?: string; ends_at?: string | null }
          | undefined;

        if (requestError.status === 423 && premiereEvent?.starts_at) {
          setPremiereLock({
            title: premiereEvent.title || t("movie.digital_premiere"),
            startsAt: premiereEvent.starts_at,
            endsAt: premiereEvent.ends_at,
            message: requestError.message,
          });
          setPlaybackUrl(null);
          setEmbedUrl(null);
          setPlaybackError(null);
          return;
        }

        setPlaybackError(requestError.message || t("player.playback_start_failed"));
        setPlaybackContentId(null);
        setCurrentEpisodeId(null);
      } finally {
        if (active) {
          setIsLoading(false);
        }
      }
    }

    void loadMovie();

    return () => {
      active = false;
    };
  }, [activeProfile?.id, currentLanguage.code, episodeId, id, isAuthenticated, isAuthLoading, navigate, openAuthModal, t, reloadKey]);

  useEffect(() => {
    playbackLease.current = { playing: false, verifiedAt: Date.now() };
    const timer = window.setInterval(() => {
      if (playbackLease.current.playing && Date.now() - playbackLease.current.verifiedAt >= 85_000) {
        playbackLease.current.playing = false;
        setPlaybackError(t('player.verification_lost'));
      }
    }, 5000);
    return () => window.clearInterval(timer);
  }, [sessionToken, t]);

  useEffect(() => {
    if (!accessExpiresAt) return;
    const remaining = new Date(accessExpiresAt).getTime() - Date.now();
    const timer = window.setTimeout(() => setPlaybackError(t('player.access_expired')), Math.max(0, Math.min(remaining, 2147483647)));
    return () => window.clearTimeout(timer);
  }, [accessExpiresAt, t]);

  if (pinProfileId) {
    return (
      <div className="fixed inset-0 z-50 bg-black">
        <ParentalPinModal
          isOpen
          title={t("parental.unlock_title")}
          description={t("parental.unlock_description")}
          submitLabel={t("parental.unlock")}
          onSubmit={async (proof) => {
            await unlockStorefrontProfile(pinProfileId, proof.pin ?? "").catch(() => {
              throw new Error(t("parental.pin_incorrect"));
            });
            setPinProfileId(null);
            setIsLoading(true);
            setReloadKey((value) => value + 1);
          }}
          onCancel={() => {
            setPinProfileId(null);
            navigate(id ? `/movie/${id}` : "/");
          }}
        />
      </div>
    );
  }

  if (isLoading || isAuthLoading) {
    return <div className="min-h-screen bg-black" />;
  }

  if (premiereLock && movie) {
    const startsAt = new Date(premiereLock.startsAt);
    const now = new Date();
    const remainingMs = Math.max(0, startsAt.getTime() - now.getTime());
    const remainingMinutes = Math.floor(remainingMs / 1000 / 60);
    const hours = Math.floor(remainingMinutes / 60);
    const minutes = remainingMinutes % 60;

    return (
      <div className="fixed inset-0 z-50 flex min-h-screen items-center justify-center bg-black px-6 text-white">
        <div className="mx-auto w-full max-w-2xl rounded-3xl border border-white/10 bg-white/5 p-8 backdrop-blur-md">
          <div className="space-y-4 text-center">
            <p className="text-sm uppercase tracking-[0.35em] text-white/60">{t("player.watch_party")}</p>
            <h1 className="text-3xl font-semibold">{movie.title}</h1>
            <p className="text-lg text-white/80">{premiereLock.title}</p>
            <p className="text-white/70">
              {premiereLock.message || t("player.playback_opens")}
            </p>
            <div className="rounded-2xl border border-white/10 bg-black/30 p-5">
              <p className="text-sm text-white/60">{t("player.starts_at")}</p>
              <p className="mt-1 text-xl font-medium">{startsAt.toLocaleString()}</p>
              <p className="mt-3 text-sm text-white/70">
                {t("player.remaining", {
                  hours: "",
                  minutes: formatCompactDuration({ hours, minutes }, currentLanguage.code),
                })}
              </p>
            </div>
          </div>
          <div className="mt-6 flex flex-wrap items-center justify-center gap-3">
            <button
              onClick={() => navigate(`/movie/${movie.id}`)}
              className="rounded-full border border-white/15 px-5 py-2 text-sm text-white/80 transition hover:bg-white/10"
            >
              {t("player.back_to_details")}
            </button>
            <button
              onClick={() => window.location.reload()}
              className="rounded-full bg-white px-5 py-2 text-sm font-medium text-black transition hover:bg-white/90"
            >
              {t("player.retry_access")}
            </button>
          </div>
        </div>
      </div>
    );
  }

  if (playbackError && movie) {
    return (
      <div className="fixed inset-0 z-50 flex min-h-screen items-center justify-center bg-black px-6 text-white">
        <div className="mx-auto w-full max-w-xl rounded-3xl border border-white/10 bg-white/5 p-8 text-center backdrop-blur-md">
          <h1 className="text-2xl font-semibold">{movie.title}</h1>
          <p className="mt-3 text-white/75">{playbackError}</p>
          <button
            onClick={() => navigate(`/movie/${movie.id}`)}
            className="mt-6 rounded-full bg-white px-5 py-2 text-sm font-medium text-black transition hover:bg-white/90"
          >
            {t("player.back_to_details")}
          </button>
        </div>
      </div>
    );
  }

  if (!isAuthenticated || !movie || !playbackUrl) {
    return null;
  }

  return (
    <div className="fixed inset-0 z-50 bg-black">
      <VideoPlayer
        movie={movie}
        sourceUrl={playbackUrl}
        embedUrl={embedUrl}
        quality={playbackQuality}
        drm={playbackDrm}
        episodeTitle={episodeTitle}
        initialPositionSeconds={initialPositionSeconds}
        subtitles={subtitles}
        playbackSessionToken={sessionToken}
        accountProfileId={activeProfile?.id ?? null}
        contentId={playbackContentId}
        seasonsData={movie.seasonsData ?? []}
        currentEpisodeId={currentEpisodeId}
        onEpisodeSelect={(nextEpisodeId) => {
          if (!id || nextEpisodeId === currentEpisodeId) {
            return;
          }

          navigate(`/watch/${id}?episode=${encodeURIComponent(nextEpisodeId)}`, { replace: false });
        }}
        onProgress={(payload) => {
          if (!sessionToken) {
            return;
          }

          if (playbackContentId === null) {
            return;
          }

          const playing = ['play', 'playing', 'heartbeat', 'progress'].includes(payload.event_type);
          if (playing && !playbackLease.current.playing) playbackLease.current.verifiedAt = Date.now();
          playbackLease.current.playing = playing;
          void updateStorefrontWatchProgress({
            session_token: sessionToken,
            content_id: playbackContentId,
            content_format_id: contentFormatId,
            episode_id: currentEpisodeId ?? null,
            position_seconds: payload.position_seconds,
            duration_seconds: payload.duration_seconds,
            watch_time_seconds: payload.watch_time_seconds,
            event_type: payload.event_type,
          }).then((response) => {
            playbackLease.current.verifiedAt = Date.now();
            if (response.session.expires_at) setAccessExpiresAt(response.session.expires_at);
          }).catch((error: RequestErrorWithPayload) => {
            if ([401, 403, 404, 409].includes(error.status ?? 0)) setPlaybackError(error.message || t('player.playback_start_failed'));
          });
        }}
        onBack={() => navigate(`/movie/${movie.id}`)}
      />
    </div>
  );
}
