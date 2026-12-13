import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import shaka from 'shaka-player';
import {
  AlertTriangleIcon,
  ArrowLeftIcon,
  CaptionsIcon,
  CheckIcon,
  ListVideoIcon,
  Loader2Icon,
  MaximizeIcon,
  MinimizeIcon,
  PauseIcon,
  PictureInPicture2Icon,
  PlayIcon,
  RotateCcwIcon,
  RotateCwIcon,
  SettingsIcon,
  Volume1Icon,
  Volume2Icon,
  VolumeXIcon,
} from 'lucide-react';
import { Movie, Season } from '../types';
import { useWallet } from '../contexts/WalletContext';
import { useLanguage } from '../contexts/LanguageContext';
import { resizedImageUrl } from '../lib/images';
import { isBunnyApiAssetUrl, isDirectMediaUrl, resolveEmbedUrl } from '../lib/videoEmbeds';
import { formatRuntimeMinutes } from '../lib/time';
import { AdBreakOverlay } from './AdBreakOverlay';
import { AdBreak, fetchAdBreaks } from '../lib/ads';

interface PlaybackDrmConfig {
  policy?: string | null;
  servers?: Record<string, string>;
  headers?: Record<string, string>;
  clear_keys?: Record<string, string>;
}

interface VideoPlayerProps {
  movie: Movie;
  sourceUrl: string;
  embedUrl?: string | null;
  quality?: string | null;
  drm?: PlaybackDrmConfig | null;
  episodeTitle?: string | null;
  initialPositionSeconds?: number;
  subtitles?: Array<{
    id: number;
    locale: string;
    label: string;
    url: string;
    is_default: boolean;
  }>;
  seasonsData?: Season[];
  currentEpisodeId?: string | null;
  onEpisodeSelect?: (episodeId: string) => void;
  onProgress?: (payload: {
    position_seconds: number;
    duration_seconds: number;
    watch_time_seconds: number;
    event_type: string;
  }) => void;
  onBack: () => void;
  /** Playback session token, used so ad frequency caps apply per view. */
  playbackSessionToken?: string | null;
  accountProfileId?: string | number | null;
  /** Numeric content id. `movie.id` carries the slug, which ad targeting cannot use. */
  contentId?: number | null;
}

type VariantTrack = shaka.extern.Track;
type TextTrack = shaka.extern.TextTrack;

type WebkitVideoElement = HTMLVideoElement & {
  webkitDisplayingFullscreen?: boolean;
  webkitEnterFullscreen?: () => void;
  webkitExitFullscreen?: () => void;
};

type PlayerJsTimeEvent = number | { seconds?: number; duration?: number } | undefined;

interface PlayerJsPlayer {
  on: (event: string, callback: (data?: PlayerJsTimeEvent) => void) => void;
  off?: (event: string, callback?: (data?: PlayerJsTimeEvent) => void) => void;
  setCurrentTime: (seconds: number) => void;
  getCurrentTime: (callback: (seconds: number) => void) => void;
  getDuration: (callback: (seconds: number) => void) => void;
  play: () => void;
  pause: () => void;
}

declare global {
  interface Window {
    playerjs?: {
      Player: new (element: HTMLIFrameElement) => PlayerJsPlayer;
    };
  }
}

let playerJsPromise: Promise<void> | null = null;

const RATES = [0.5, 0.75, 1, 1.25, 1.5, 2];

function asStringRecord(value: unknown) {
  if (!value || Array.isArray(value) || typeof value !== 'object') {
    return {};
  }

  return Object.fromEntries(
    Object.entries(value as Record<string, unknown>).filter(
      (entry): entry is [string, string] => typeof entry[1] === 'string' && entry[1].trim() !== '',
    ),
  );
}

function formatTime(seconds: number) {
  if (!Number.isFinite(seconds) || seconds <= 0) {
    return '0:00';
  }

  const totalSeconds = Math.floor(seconds);
  const hrs = Math.floor(totalSeconds / 3600);
  const mins = Math.floor((totalSeconds % 3600) / 60);
  const secs = totalSeconds % 60;

  if (hrs > 0) {
    return `${hrs}:${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
  }

  return `${mins}:${String(secs).padStart(2, '0')}`;
}

function qualityLabel(track: VariantTrack) {
  if (track.height) {
    return `${track.height}p`;
  }

  if (track.bandwidth) {
    return `${Math.round(track.bandwidth / 1000)} kbps`;
  }

  return track.label || `Track ${track.id}`;
}

function mobileEmbedUrl(url: string, inline: boolean) {
  if (!/https?:\/\/[^/]*mediadelivery\.net\/embed\//i.test(url)) {
    return url;
  }

  const parameters: string[] = [];
  if (!/[?&]compactControls=/i.test(url)) {
    parameters.push('compactControls=true');
  }
  if (!/[?&]preload=/i.test(url)) {
    parameters.push('preload=true');
  }
  // Native iOS fullscreen covers every DOM element, so with ads scheduled the
  // film must stay inline or a mid/post-roll plays invisibly behind it.
  if (inline) {
    url = url.replace(/([?&])playsinline=[^&]*/i, '$1playsinline=true');
    if (!/[?&]playsinline=/i.test(url)) parameters.push('playsinline=true');
  } else if (!/[?&]playsinline=/i.test(url)) {
    parameters.push('playsinline=false');
  }

  return parameters.length > 0 ? `${url}${url.includes('?') ? '&' : '?'}${parameters.join('&')}` : url;
}

function embedUrlWithStartTime(url: string, initialPositionSeconds: number) {
  if (initialPositionSeconds < 5 || !/https?:\/\/[^/]*mediadelivery\.net\/embed\//i.test(url)) {
    return url;
  }

  try {
    const parsedUrl = new URL(url);
    parsedUrl.searchParams.set('t', String(Math.floor(initialPositionSeconds)));
    return parsedUrl.toString();
  } catch {
    return url;
  }
}

function loadPlayerJs() {
  if (window.playerjs?.Player) {
    return Promise.resolve();
  }

  if (playerJsPromise) {
    return playerJsPromise;
  }

  playerJsPromise = new Promise<void>((resolve, reject) => {
    const existingScript = document.querySelector<HTMLScriptElement>('script[data-filmoteca-playerjs]');
    const script = existingScript ?? document.createElement('script');

    script.addEventListener('load', () => resolve(), { once: true });
    script.addEventListener('error', () => {
      playerJsPromise = null;
      reject(new Error('Player API could not be loaded.'));
    }, { once: true });

    if (!existingScript) {
      script.src = 'https://assets.mediadelivery.net/playerjs/playerjs-latest.min.js';
      script.async = true;
      script.dataset.filmotecaPlayerjs = 'true';
      document.head.appendChild(script);
    }
  });

  return playerJsPromise;
}

function playerTimeValue(data: PlayerJsTimeEvent) {
  if (typeof data === 'number') {
    return Number.isFinite(data) ? data : 0;
  }

  return Number.isFinite(data?.seconds) ? Number(data?.seconds) : 0;
}

function uniqueVariantTracks(tracks: VariantTrack[]) {
  const seen = new Set<string>();

  return tracks
    .filter((track) => track.type === 'variant')
    .sort((a, b) => (b.height ?? 0) - (a.height ?? 0) || b.bandwidth - a.bandwidth)
    .filter((track) => {
      const key = `${track.height ?? 0}-${track.bandwidth}`;
      if (seen.has(key)) {
        return false;
      }

      seen.add(key);
      return true;
    });
}

function drmConfig(drm?: PlaybackDrmConfig | null) {
  if (!drm) {
    return {};
  }

  const servers = asStringRecord(drm.servers);
  const clearKeys = asStringRecord(drm.clear_keys);
  const headers = asStringRecord(drm.headers);
  const config: { drm?: Record<string, unknown> } = {};

  if (Object.keys(servers).length > 0 || Object.keys(clearKeys).length > 0) {
    config.drm = {};
  }

  if (config.drm && Object.keys(servers).length > 0) {
    config.drm.servers = servers;

    if (Object.keys(headers).length > 0) {
      config.drm.advanced = Object.fromEntries(
        Object.keys(servers).map((keySystem) => [
          keySystem,
          { headers },
        ]),
      );
    }
  }

  if (config.drm && Object.keys(clearKeys).length > 0) {
    config.drm.clearKeys = clearKeys;
  }

  return config;
}

export function VideoPlayer({
  movie,
  sourceUrl,
  embedUrl,
  quality,
  drm,
  episodeTitle,
  initialPositionSeconds = 0,
  subtitles = [],
  seasonsData = [],
  currentEpisodeId,
  onEpisodeSelect,
  onProgress,
  onBack,
  playbackSessionToken,
  accountProfileId,
  contentId,
}: VideoPlayerProps) {
  const { getTimeRemaining } = useWallet();
  const { t, currentLanguage } = useLanguage();
  const timeRemaining = getTimeRemaining(movie.id);
  const containerRef = useRef<HTMLDivElement | null>(null);
  const videoRef = useRef<HTMLVideoElement | null>(null);
  const iframeRef = useRef<HTMLIFrameElement | null>(null);
  const playerRef = useRef<shaka.Player | null>(null);
  const autoFullscreenRef = useRef(false);
  const watchSecondsRef = useRef(0);
  const progressRef = useRef(onProgress);
  const embedPositionRef = useRef(0);
  const embedDurationRef = useRef(0);
  const embedPlayingRef = useRef(false);
  const embedPlayerRef = useRef<PlayerJsPlayer | null>(null);
  // Session-history bookkeeping for the Bunny iframe; see handleEmbedLoad.
  const embedHistoryRef = useRef({ loads: 0, historyLength: 0, entriesBehind: 0 });
  const [isReady, setIsReady] = useState(false);
  const [isPlaying, setIsPlaying] = useState(false);
  // Ad breaks for this playback. Resolved once per session; `played` is flipped
  // in place so a break never repeats after a seek.
  const adBreaksRef = useRef<AdBreak[]>([]);
  const [activeAdBreak, setActiveAdBreak] = useState<AdBreak | null>(null);
  const [adsResolved, setAdsResolved] = useState(false);
  const [hasAdBreaks, setHasAdBreaks] = useState(false);
  const activeAdBreakRef = useRef<AdBreak | null>(null);
  // The film is held back until we know whether a pre-roll runs, and through
  // the pre-roll itself. Starting it and pausing it a moment later is what lost
  // ads on phones: iOS pauses the ad <video> as soon as another one starts, and
  // the Bunny iframe can grab native fullscreen on top of the overlay.
  const [contentHeld, setContentHeld] = useState(Boolean(contentId));
  const contentHeldRef = useRef(contentHeld);
  const [isBuffering, setIsBuffering] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [duration, setDuration] = useState(0);
  const [currentTime, setCurrentTime] = useState(0);
  const [bufferedPercent, setBufferedPercent] = useState(0);
  const [volume, setVolume] = useState(1);
  const [isMuted, setIsMuted] = useState(false);
  const [isFullscreen, setIsFullscreen] = useState(false);
  const [selectedRate, setSelectedRate] = useState(1);
  const [variantTracks, setVariantTracks] = useState<VariantTrack[]>([]);
  const [selectedVariant, setSelectedVariant] = useState<'auto' | number>('auto');
  const [textTracks, setTextTracks] = useState<TextTrack[]>([]);
  const [selectedText, setSelectedText] = useState<'off' | number>('off');
  const [settingsPanel, setSettingsPanel] = useState<'quality' | 'speed' | 'subtitles' | null>(null);
  const [selectedSeasonNumber, setSelectedSeasonNumber] = useState<number | null>(null);
  const [isEpisodeRailOpen, setIsEpisodeRailOpen] = useState(false);
  const resolvedEmbedUrl = useMemo(() => {
    const url = resolveEmbedUrl(sourceUrl, embedUrl);
    return url ? embedUrlWithStartTime(mobileEmbedUrl(url, hasAdBreaks), initialPositionSeconds) : null;
  }, [embedUrl, hasAdBreaks, initialPositionSeconds, sourceUrl]);
  const shouldUseExternalEmbed = Boolean(resolvedEmbedUrl && !isDirectMediaUrl(sourceUrl));
  const sortedSeasonsData = useMemo(
    () =>
      seasonsData
        .map((season) => ({
          ...season,
          episodes: [...season.episodes].sort((left, right) => left.episodeNumber - right.episodeNumber),
        }))
        .sort((left, right) => left.seasonNumber - right.seasonNumber),
    [seasonsData],
  );
  const hasEpisodes = sortedSeasonsData.length > 0 && sortedSeasonsData.some((season) => season.episodes.length > 0);
  const activeEpisode = sortedSeasonsData.flatMap((season) => season.episodes).find((episode) => episode.id === currentEpisodeId) ?? null;
  const activeSeasonNumber = activeEpisode
    ? sortedSeasonsData.find((season) => season.episodes.some((episode) => episode.id === activeEpisode.id))?.seasonNumber
    : sortedSeasonsData[0]?.seasonNumber ?? null;
  const selectedSeason = sortedSeasonsData.find((season) => season.seasonNumber === (selectedSeasonNumber ?? activeSeasonNumber))
    ?? sortedSeasonsData[0]
    ?? null;

  useEffect(() => {
    if (activeSeasonNumber !== null) {
      setSelectedSeasonNumber(activeSeasonNumber);
    }
  }, [activeSeasonNumber]);

  useEffect(() => {
    progressRef.current = onProgress;
  }, [onProgress]);

  const syncProgress = useCallback((eventType: string) => {
    const video = videoRef.current;
    if (!video || !progressRef.current) {
      return;
    }

    progressRef.current({
      position_seconds: Math.floor(video.currentTime || 0),
      duration_seconds: Math.floor(video.duration || 0),
      watch_time_seconds: watchSecondsRef.current,
      event_type: eventType,
    });
  }, []);

  const syncEmbedProgress = useCallback((eventType: string) => {
    if (!progressRef.current) {
      return;
    }

    progressRef.current({
      position_seconds: Math.floor(embedPositionRef.current || 0),
      duration_seconds: Math.floor(embedDurationRef.current || 0),
      watch_time_seconds: watchSecondsRef.current,
      event_type: eventType,
    });
  }, []);

  useEffect(() => {
    embedHistoryRef.current = { loads: 0, historyLength: 0, entriesBehind: 0 };
  }, [resolvedEmbedUrl]);

  useEffect(() => {
    watchSecondsRef.current = 0;
    embedPositionRef.current = initialPositionSeconds;
    embedDurationRef.current = 0;
    embedPlayingRef.current = false;
  }, [initialPositionSeconds, sourceUrl]);

  useEffect(() => {
    if (!shouldUseExternalEmbed || !resolvedEmbedUrl || !/mediadelivery\.net\/embed\//i.test(resolvedEmbedUrl)) {
      return;
    }

    const iframe = iframeRef.current;
    if (!iframe) {
      return;
    }

    let active = true;
    let player: PlayerJsPlayer | null = null;
    let heartbeat: number | null = null;

    const onReady = () => {
      if (!player || !active) return;

      player.getDuration((seconds) => {
        if (active && Number.isFinite(seconds)) embedDurationRef.current = seconds;
      });
      player.getCurrentTime((seconds) => {
        if (active && Number.isFinite(seconds)) embedPositionRef.current = seconds;
      });

      if (initialPositionSeconds >= 5) {
        player.setCurrentTime(initialPositionSeconds);
      }
    };
    const onTimeUpdate = (data?: PlayerJsTimeEvent) => {
      const position = playerTimeValue(data);
      if (position > 0 || embedPositionRef.current === 0) embedPositionRef.current = position;
      if (typeof data === 'object' && data && Number.isFinite(data.duration)) {
        embedDurationRef.current = Number(data.duration);
      }

      // Mid-rolls are evaluated from reported position, so seeking past a break
      // skips it rather than queueing it up.
      const due = adBreaksRef.current.find(
        (item) =>
          item.placement === 'mid-roll'
          && !item.played
          && Number.isFinite(item.timeOffsetSeconds)
          && position >= item.timeOffsetSeconds,
      );
      if (due) {
        due.played = true;
        player?.pause();
        setActiveAdBreak(due);
      }
    };
    const onPlay = () => {
      embedPlayingRef.current = true;
      setIsPlaying(true);
      syncEmbedProgress('play');
    };
    const onPause = () => {
      embedPlayingRef.current = false;
      setIsPlaying(false);
      syncEmbedProgress('pause');
    };
    const onEnded = () => {
      embedPlayingRef.current = false;
      setIsPlaying(false);
      syncEmbedProgress('complete');

      const postRoll = adBreaksRef.current.find(
        (item) => item.placement === 'post-roll' && !item.played,
      );
      if (postRoll) {
        postRoll.played = true;
        setActiveAdBreak(postRoll);
      }
    };

    void loadPlayerJs()
      .then(() => {
        if (!active || !window.playerjs?.Player) return;

        player = new window.playerjs.Player(iframe);
        embedPlayerRef.current = player;
        player.on('ready', onReady);
        player.on('timeupdate', onTimeUpdate);
        player.on('play', onPlay);
        player.on('pause', onPause);
        player.on('ended', onEnded);
        player.on('seeked', onTimeUpdate);

        heartbeat = window.setInterval(() => {
          if (embedPlayingRef.current) {
            watchSecondsRef.current += 5;
            syncEmbedProgress('heartbeat');
          }
        }, 5000);
      })
      .catch(() => {
        // Iframe playback still works; the start-time query parameter remains the resume fallback.
      });

    return () => {
      active = false;
      if (embedPlayerRef.current === player) embedPlayerRef.current = null;
      if (embedPositionRef.current > 0) syncEmbedProgress('stop');
      if (heartbeat !== null) window.clearInterval(heartbeat);
      // On unmount React has already removed the iframe, and player.js posts
      // each `off` to its contentWindow, now null. That throw used to escape
      // the cleanup and take the whole app down to a black screen on Back.
      try {
        player?.off?.('ready', onReady);
        player?.off?.('timeupdate', onTimeUpdate);
        player?.off?.('play', onPlay);
        player?.off?.('pause', onPause);
        player?.off?.('ended', onEnded);
        player?.off?.('seeked', onTimeUpdate);
      } catch {
        // Nothing left to unsubscribe from.
      }
    };
  }, [contentHeld, initialPositionSeconds, resolvedEmbedUrl, shouldUseExternalEmbed, syncEmbedProgress]);

  useEffect(() => {
    if (shouldUseExternalEmbed) {
      return;
    }

    const video = videoRef.current;
    if (!video) {
      return;
    }

    let active = true;
    shaka.polyfill.installAll();
    setIsReady(false);
    setError(null);

    async function load() {
      if (isBunnyApiAssetUrl(sourceUrl)) {
        setError(
          'URL-ul Bunny primit nu este un manifest video. Setează un library ID numeric + video ID valid pentru embed, sau pune un stream_url direct către .m3u8/.mpd/.mp4.',
        );
        return;
      }

      if (!video || !shaka.Player.isBrowserSupported()) {
        setError('Browserul nu suportă playback modern pentru acest stream.');
        return;
      }

      const player = new shaka.Player();
      playerRef.current = player;
      await player.attach(video);
      player.configure({
        abr: { enabled: true },
        streaming: {
          bufferingGoal: 30,
          rebufferingGoal: 3,
          retryParameters: { maxAttempts: 4, baseDelay: 700, backoffFactor: 2, fuzzFactor: 0.5 },
        },
        ...drmConfig(drm),
      });

      player.addEventListener('error', (event) => {
        const detail = (event as CustomEvent).detail as { message?: string; code?: number } | undefined;
        setError(detail?.message || `Playback error${detail?.code ? ` ${detail.code}` : ''}.`);
      });
      player.addEventListener('buffering', (event) => {
        setIsBuffering(Boolean((event as CustomEvent).detail?.buffering));
      });
      player.addEventListener('variantchanged', () => {
        if (active) {
          setVariantTracks(uniqueVariantTracks(player.getVariantTracks()));
        }
      });
      player.addEventListener('textchanged', () => {
        if (active) {
          const activeTrack = player.getTextTracks().find((track) => track.active);
          setSelectedText(activeTrack?.id ?? 'off');
        }
      });

      try {
        await player.load(sourceUrl, initialPositionSeconds || undefined);
        if (!active) {
          return;
        }

        const variants = uniqueVariantTracks(player.getVariantTracks());
        const tracks = player.getTextTracks();
        setVariantTracks(variants);
        setTextTracks(tracks);
        setSelectedVariant('auto');
        setSelectedText(tracks.find((track) => track.active)?.id ?? 'off');
        setIsReady(true);
        if (!contentHeldRef.current) {
          void video.play().catch(() => setIsPlaying(false));
        }
      } catch (loadError) {
        const message = loadError instanceof Error ? loadError.message : 'Nu am putut porni stream-ul.';
        if (active) {
          setError(message);
        }
      }
    }

    void load();

    return () => {
      active = false;
      void playerRef.current?.destroy();
      playerRef.current = null;
    };
  }, [drm, initialPositionSeconds, shouldUseExternalEmbed, sourceUrl]);

  useEffect(() => {
    if (shouldUseExternalEmbed) {
      return;
    }

    const video = videoRef.current;
    if (!video) {
      return;
    }

    const updateTime = () => {
      setCurrentTime(video.currentTime || 0);
      setDuration(Number.isFinite(video.duration) ? video.duration : 0);

      if (video.buffered.length > 0 && Number.isFinite(video.duration) && video.duration > 0) {
        setBufferedPercent(Math.min(100, (video.buffered.end(video.buffered.length - 1) / video.duration) * 100));
      }
    };
    const onPlay = () => {
      // A tap on the film, a media key or autoplay must not start it under an ad.
      if (activeAdBreakRef.current || contentHeldRef.current) {
        video.pause();
        return;
      }
      setIsPlaying(true);
      syncProgress('play');
    };
    const onPause = () => {
      setIsPlaying(false);
      syncProgress('pause');
    };
    const onEnded = () => {
      setIsPlaying(false);
      syncProgress('complete');

      const postRoll = adBreaksRef.current.find(
        (item) => item.placement === 'post-roll' && !item.played,
      );
      if (postRoll) {
        postRoll.played = true;
        setActiveAdBreak(postRoll);
      }
    };

    // Mid-rolls fire from timeupdate rather than a timer so seeking past a break
    // skips it instead of queueing it up.
    const checkMidRoll = () => {
      if (video.paused) return;

      const due = adBreaksRef.current.find(
        (item) =>
          item.placement === 'mid-roll'
          && !item.played
          && Number.isFinite(item.timeOffsetSeconds)
          && video.currentTime >= item.timeOffsetSeconds,
      );

      if (due) {
        due.played = true;
        video.pause();
        setActiveAdBreak(due);
      }
    };

    video.addEventListener('timeupdate', checkMidRoll);
    video.addEventListener('timeupdate', updateTime);
    video.addEventListener('durationchange', updateTime);
    video.addEventListener('progress', updateTime);
    video.addEventListener('playing', onPlay);
    video.addEventListener('pause', onPause);
    video.addEventListener('ended', onEnded);

    const heartbeat = window.setInterval(() => {
      if (!video.paused && !video.ended) {
        watchSecondsRef.current += 5;
        syncProgress('heartbeat');
      }
    }, 5000);

    return () => {
      syncProgress('stop');
      video.removeEventListener('timeupdate', checkMidRoll);
      video.removeEventListener('timeupdate', updateTime);
      video.removeEventListener('durationchange', updateTime);
      video.removeEventListener('progress', updateTime);
      video.removeEventListener('playing', onPlay);
      video.removeEventListener('pause', onPause);
      video.removeEventListener('ended', onEnded);
      window.clearInterval(heartbeat);
    };
  }, [shouldUseExternalEmbed, syncProgress]);

  /**
   * Pauses whichever player is showing the film.
   *
   * On the Bunny iframe path we drive their player through the player.js bridge
   * that is already loaded for progress tracking, so ad breaks need no
   * configuration on Bunny's side and the DRM playback they handle is untouched.
   */
  const pauseActivePlayer = useCallback(() => {
    if (shouldUseExternalEmbed) {
      embedPlayerRef.current?.pause();
      return;
    }
    videoRef.current?.pause();
  }, [shouldUseExternalEmbed]);

  /**
   * Any navigation inside the iframe after its first load adds an entry to the
   * tab's history. The browser Back button then rewinds the iframe instead of
   * leaving the page: the URL stays on /watch and Bunny shows an error on a
   * black screen. A reload that did not grow history.length is exactly that
   * traversal, so finish what the viewer asked for and leave the player,
   * skipping any iframe entries still in the way.
   */
  const handleEmbedLoad = useCallback(() => {
    const state = embedHistoryRef.current;
    const length = window.history.length;
    state.loads += 1;

    if (state.loads === 1) {
      state.historyLength = length;
      return;
    }

    if (length > state.historyLength) {
      state.entriesBehind += length - state.historyLength;
      state.historyLength = length;
      return;
    }

    // Browsers cap history.length (50 in Chrome); past that it says nothing.
    if (length >= 50) return;

    state.entriesBehind = Math.max(0, state.entriesBehind - 1);
    window.history.go(-(state.entriesBehind + 1));
  }, []);

  /** Lets the film start; mounts the iframe or plays our own <video>. */
  const releaseContent = useCallback(() => {
    if (!contentHeldRef.current) return;
    contentHeldRef.current = false;
    setContentHeld(false);

    const video = videoRef.current;
    if (!shouldUseExternalEmbed && video && video.readyState > 0 && video.paused) {
      void video.play().catch(() => setIsPlaying(false));
    }
  }, [shouldUseExternalEmbed]);

  /** Resumes the film once a break ends, is skipped, or fails. */
  const handleAdFinished = useCallback(() => {
    activeAdBreakRef.current = null;
    setActiveAdBreak(null);

    if (contentHeldRef.current) {
      releaseContent();
      return;
    }

    if (shouldUseExternalEmbed) {
      embedPlayerRef.current?.play();
      return;
    }

    const video = videoRef.current;
    if (video && !video.ended) {
      void video.play().catch(() => undefined);
    }
  }, [releaseContent, shouldUseExternalEmbed]);

  // A pre-roll can resolve before Bunny's player.js bridge finishes loading, in
  // which case the first pause call reaches nothing and the film plays behind
  // the ad. Re-issue it once the break is on screen.
  useEffect(() => {
    activeAdBreakRef.current = activeAdBreak;
    if (!activeAdBreak) return;

    // iOS plays our own <video> in native fullscreen, which sits above every
    // DOM element including the ad overlay. Leave it so the break is visible.
    const video = videoRef.current as WebkitVideoElement | null;
    if (video?.webkitDisplayingFullscreen && video.webkitExitFullscreen) {
      video.webkitExitFullscreen();
    }

    pauseActivePlayer();
    const retry = window.setTimeout(pauseActivePlayer, 800);
    return () => window.clearTimeout(retry);
  }, [activeAdBreak, pauseActivePlayer]);

  // Resolve ad breaks once per playback. Covers both playback paths: our own
  // <video> element, and Bunny's iframe driven through the player.js bridge.
  useEffect(() => {
    if (adsResolved || !contentId) {
      return;
    }

    const controller = new AbortController();
    // A slow ad server must not hold the film back for long.
    let timedOut = false;
    const timeout = window.setTimeout(() => {
      timedOut = true;
      controller.abort();
    }, 4000);

    void fetchAdBreaks({
      contentId,
      sessionToken: playbackSessionToken,
      accountProfileId,
      platform: 'web',
      signal: controller.signal,
    }).then((breaks) => {
      window.clearTimeout(timeout);
      if (controller.signal.aborted && !timedOut) return;
      adBreaksRef.current = breaks;
      setHasAdBreaks(breaks.length > 0);
      setAdsResolved(true);

      const preRoll = breaks.find((item) => item.placement === 'pre-roll');
      if (preRoll) {
        preRoll.played = true;
        pauseActivePlayer();
        activeAdBreakRef.current = preRoll;
        setActiveAdBreak(preRoll);
        return;
      }

      releaseContent();
    });

    return () => {
      window.clearTimeout(timeout);
      controller.abort();
    };
  }, [accountProfileId, adsResolved, contentId, pauseActivePlayer, playbackSessionToken, releaseContent]);

  useEffect(() => {
    const video = videoRef.current as WebkitVideoElement | null;
    const onFullscreenChange = () => {
      const fullscreenActive = Boolean(document.fullscreenElement);
      if (!fullscreenActive) {
        autoFullscreenRef.current = false;
      }
      setIsFullscreen(fullscreenActive);
    };
    const onWebkitBeginFullscreen = () => setIsFullscreen(true);
    const onWebkitEndFullscreen = () => {
      autoFullscreenRef.current = false;
      setIsFullscreen(false);
    };

    document.addEventListener('fullscreenchange', onFullscreenChange);
    video?.addEventListener('webkitbeginfullscreen', onWebkitBeginFullscreen);
    video?.addEventListener('webkitendfullscreen', onWebkitEndFullscreen);

    return () => {
      document.removeEventListener('fullscreenchange', onFullscreenChange);
      video?.removeEventListener('webkitbeginfullscreen', onWebkitBeginFullscreen);
      video?.removeEventListener('webkitendfullscreen', onWebkitEndFullscreen);
    };
  }, []);

  const subtitleOptions = useMemo(
    () => [
      ...textTracks.map((track) => ({
        id: track.id,
        label: track.label || track.language.toUpperCase(),
        source: 'manifest' as const,
      })),
      ...subtitles.map((track) => ({
        id: track.id,
        label: track.label,
        source: 'external' as const,
      })),
    ],
    [subtitles, textTracks],
  );

  const enterFullscreen = useCallback(async (automatic = false) => {
    const container = containerRef.current;
    const video = videoRef.current as WebkitVideoElement | null;

    if (!container || document.fullscreenElement || video?.webkitDisplayingFullscreen) {
      return;
    }
    // Native video fullscreen (the iPhone fallback below) would hide the ad.
    const nativeOnly = !container.requestFullscreen;
    if (nativeOnly && activeAdBreakRef.current) {
      return;
    }

    try {
      if (container.requestFullscreen) {
        await container.requestFullscreen({ navigationUI: 'hide' });
        autoFullscreenRef.current = automatic;
        return;
      }
    } catch {
      // iOS commonly requires its native video fullscreen API instead.
    }

    if (video?.webkitEnterFullscreen) {
      try {
        video.webkitEnterFullscreen();
        autoFullscreenRef.current = automatic;
      } catch {
        // Fullscreen can be rejected when the browser requires a fresh user gesture.
      }
    }
  }, []);

  const toggleFullscreen = useCallback(() => {
    const video = videoRef.current as WebkitVideoElement | null;

    if (document.fullscreenElement) {
      autoFullscreenRef.current = false;
      void document.exitFullscreen();
      return;
    }

    if (video?.webkitDisplayingFullscreen && video.webkitExitFullscreen) {
      autoFullscreenRef.current = false;
      video.webkitExitFullscreen();
      return;
    }

    void enterFullscreen(false);
  }, [enterFullscreen]);

  useEffect(() => {
    const landscape = window.matchMedia('(orientation: landscape)');
    const mobileViewport = window.matchMedia('(max-width: 1024px) and (pointer: coarse)');

    const syncOrientationFullscreen = () => {
      if (landscape.matches && mobileViewport.matches) {
        window.setTimeout(() => void enterFullscreen(true), 150);
        return;
      }

      if (autoFullscreenRef.current && document.fullscreenElement === containerRef.current) {
        autoFullscreenRef.current = false;
        void document.exitFullscreen();
      }
    };

    landscape.addEventListener('change', syncOrientationFullscreen);
    syncOrientationFullscreen();

    return () => landscape.removeEventListener('change', syncOrientationFullscreen);
  }, [enterFullscreen]);

  const togglePlay = useCallback(() => {
    if (shouldUseExternalEmbed) {
      const embedPlayer = embedPlayerRef.current;
      if (!embedPlayer) return;

      if (embedPlayingRef.current) {
        embedPlayer.pause();
      } else {
        embedPlayer.play();
      }
      return;
    }

    const video = videoRef.current;
    if (!video) {
      return;
    }

    if (video.paused) {
      void video.play();
    } else {
      video.pause();
    }

    if (window.matchMedia('(orientation: landscape) and (max-width: 1024px)').matches) {
      void enterFullscreen(false);
    }
  }, [enterFullscreen, shouldUseExternalEmbed]);

  useEffect(() => {
    const handleKeyboardPlayback = (event: KeyboardEvent) => {
      if (event.code !== 'Space' || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
        return;
      }

      const target = event.target as HTMLElement | null;
      if (target?.closest('input, textarea, select, button, a, [contenteditable="true"]')) {
        return;
      }

      event.preventDefault();
      togglePlay();
    };

    document.addEventListener('keydown', handleKeyboardPlayback);
    return () => document.removeEventListener('keydown', handleKeyboardPlayback);
  }, [togglePlay]);

  const seekBy = (seconds: number) => {
    const video = videoRef.current;
    if (!video) {
      return;
    }

    video.currentTime = Math.min(Math.max(0, video.currentTime + seconds), video.duration || video.currentTime + seconds);
  };

  const seekToPercent = (percent: number) => {
    const video = videoRef.current;
    if (!video || !duration) {
      return;
    }

    video.currentTime = (percent / 100) * duration;
  };

  const setPlayerVolume = (nextVolume: number) => {
    const video = videoRef.current;
    const normalized = Math.min(1, Math.max(0, nextVolume));
    setVolume(normalized);
    setIsMuted(normalized === 0);

    if (video) {
      video.volume = normalized;
      video.muted = normalized === 0;
    }
  };

  const toggleMute = () => {
    const video = videoRef.current;
    if (!video) {
      return;
    }

    video.muted = !video.muted;
    setIsMuted(video.muted);
  };

  const setPlaybackRate = (rate: number) => {
    if (videoRef.current) {
      videoRef.current.playbackRate = rate;
    }

    setSelectedRate(rate);
    setSettingsPanel(null);
  };

  const selectVariant = (variant: 'auto' | VariantTrack) => {
    const player = playerRef.current;
    if (!player) {
      return;
    }

    if (variant === 'auto') {
      player.configure('abr.enabled', true);
      setSelectedVariant('auto');
    } else {
      player.configure('abr.enabled', false);
      player.selectVariantTrack(variant, true, 5);
      setSelectedVariant(variant.id);
    }

    setSettingsPanel(null);
  };

  const selectSubtitle = async (id: 'off' | number) => {
    const player = playerRef.current;
    const video = videoRef.current;
    setSelectedText(id);

    if (id === 'off') {
      player?.selectTextTrack(null);
      Array.from(video?.textTracks ?? []).forEach((track) => {
        track.mode = 'disabled';
      });
      setSettingsPanel(null);
      return;
    }

    const manifestTrack = textTracks.find((track) => track.id === id);
    if (manifestTrack && player) {
      player.selectTextTrack(manifestTrack);
      setSettingsPanel(null);
      return;
    }

    Array.from(video?.textTracks ?? []).forEach((track) => {
      track.mode = Number(track.id) === id ? 'showing' : 'disabled';
    });
    setSettingsPanel(null);
  };

  const enterPictureInPicture = () => {
    const video = videoRef.current;
    if (!video || !document.pictureInPictureEnabled) {
      return;
    }

    void video.requestPictureInPicture();
  };

  const episodeRail = hasEpisodes && selectedSeason && isEpisodeRailOpen ? (
    <div className="pointer-events-auto mb-3 max-h-[34vh] overflow-hidden rounded-2xl border border-white/10 bg-black/80 p-3 text-white shadow-2xl backdrop-blur-md">
      <div className="mb-3 flex gap-2 overflow-x-auto pb-1">
        {sortedSeasonsData.map((season) => (
          <button
            key={season.id}
            type="button"
            onClick={() => setSelectedSeasonNumber(season.seasonNumber)}
            className={`shrink-0 rounded-full px-4 py-1.5 text-sm font-medium transition ${
              selectedSeason.seasonNumber === season.seasonNumber
                ? 'bg-white text-black'
                : 'bg-white/10 text-white/75 hover:bg-white/15 hover:text-white'
            }`}
          >
            {season.title || t('movie.season', { number: season.seasonNumber })}
          </button>
        ))}
      </div>
      <div className="flex gap-3 overflow-x-auto pb-1">
        {selectedSeason.episodes.map((episode) => {
          const isActiveEpisode = episode.id === currentEpisodeId;
          return (
            <button
              key={episode.id}
              type="button"
              onClick={() => onEpisodeSelect?.(episode.id)}
              className={`flex w-64 shrink-0 gap-3 rounded-xl border p-2 text-left transition ${
                isActiveEpisode
                  ? 'border-white bg-white/15'
                  : 'border-white/10 bg-white/5 hover:border-white/30 hover:bg-white/10'
              }`}
            >
              <div className="relative aspect-video w-24 shrink-0 overflow-hidden rounded-lg bg-white/10">
                <img
                  src={resizedImageUrl(episode.thumbnailUrl || episode.backdropUrl || movie.backdropUrl || movie.posterUrl, { width: 240, height: 135 })}
                  alt={episode.title}
                  className="h-full w-full object-cover"
                />
                {isActiveEpisode ? <div className="absolute inset-x-0 bottom-0 h-1 bg-accent" /> : null}
              </div>
              <div className="min-w-0">
                <div className="truncate text-sm font-semibold">
                  E{episode.episodeNumber} · {episode.title}
                </div>
                <div className="mt-1 text-xs text-white/55">
                  {episode.runtimeMinutes ? formatRuntimeMinutes(episode.runtimeMinutes, currentLanguage.code) : t('movie.episode', { number: episode.episodeNumber })}
                </div>
              </div>
            </button>
          );
        })}
      </div>
    </div>
  ) : null;

  const episodeToggle = hasEpisodes ? (
    <button
      type="button"
      onClick={() => setIsEpisodeRailOpen((current) => !current)}
      className={`inline-flex items-center gap-2 rounded-full border px-4 py-2 text-sm font-semibold shadow-lg backdrop-blur-md transition sm:px-5 sm:py-2.5 ${
        isEpisodeRailOpen
          ? 'border-white bg-white text-black hover:bg-white/90'
          : 'border-white/20 bg-black/55 text-white hover:border-white/40 hover:bg-white/10'
      }`}
      title={t('movie.episodes')}
    >
      <ListVideoIcon className="h-5 w-5" />
      <span>{t('movie.episodes')}</span>
      <span className={`h-2 w-2 rounded-full ${isEpisodeRailOpen ? 'bg-accent' : 'bg-white/45'}`} />
    </button>
  ) : null;

  if (shouldUseExternalEmbed && resolvedEmbedUrl) {
    return (
      <div ref={containerRef} className="player-viewport relative w-full overflow-hidden bg-black">
        {/* Mounted only once the pre-roll is decided, so Bunny cannot start
            the film (or take over the screen on iOS) underneath the ad. */}
        {!contentHeld && (
          <iframe
            // A new element per URL: changing src on a live iframe would push
            // a history entry that the Back button then lands on.
            key={resolvedEmbedUrl}
            ref={iframeRef}
            onLoad={handleEmbedLoad}
            title={`${movie.title} player`}
            src={resolvedEmbedUrl}
            className="h-full w-full border-0"
            allow="accelerometer; gyroscope; autoplay; encrypted-media; picture-in-picture; fullscreen"
            allowFullScreen
          />
        )}

        {/* Covers Bunny's player while an ad plays; their player is paused
            through the player.js bridge, so nothing changes on Bunny's side. */}
        {activeAdBreak && (
          <AdBreakOverlay adBreak={activeAdBreak} onFinished={handleAdFinished} />
        )}
        <div className="player-safe-top pointer-events-none absolute inset-x-0 top-0 z-20 bg-gradient-to-b from-black/90 via-black/40 to-transparent">
          <div className="pointer-events-auto flex items-center justify-between gap-4">
            <div className="flex min-w-0 items-center gap-3">
              <button onClick={onBack} className="rounded-full bg-black/50 p-2 text-white transition hover:bg-black/70">
                <ArrowLeftIcon className="h-6 w-6" />
              </button>
              <div className="min-w-0">
                <h1 className="truncate text-base font-bold text-white sm:text-xl">{movie.title}</h1>
                {episodeTitle ? <p className="truncate text-xs text-gray-300 sm:text-sm">{episodeTitle}</p> : null}
              </div>
            </div>
            <div className="flex shrink-0 items-center gap-2">
              {episodeToggle}
              <button
                type="button"
                onClick={toggleFullscreen}
                className="shrink-0 rounded-full bg-black/50 p-2 text-white transition hover:bg-black/70"
                title={t('player.fullscreen')}
                aria-label={t('player.fullscreen')}
              >
                {isFullscreen ? <MinimizeIcon className="h-5 w-5" /> : <MaximizeIcon className="h-5 w-5" />}
              </button>
            </div>
          </div>
          {episodeRail}
        </div>
      </div>
    );
  }

  return (
    <div
      ref={containerRef}
      className="player-viewport group relative flex w-full items-center justify-center overflow-hidden bg-black"
      onDoubleClick={toggleFullscreen}
    >
      {activeAdBreak && (
        <AdBreakOverlay adBreak={activeAdBreak} onFinished={handleAdFinished} />
      )}

      <video
        ref={videoRef}
        className="h-full w-full bg-black object-contain"
        playsInline
        crossOrigin="anonymous"
        poster={movie.backdropUrl || movie.posterUrl}
        onClick={togglePlay}
      >
        {subtitles.map((track) => (
          <track
            key={track.id}
            id={String(track.id)}
            src={track.url}
            kind="subtitles"
            srcLang={track.locale}
            label={track.label}
            default={track.is_default}
          />
        ))}
      </video>

      <div className="player-safe-top pointer-events-none absolute inset-x-0 top-0 z-20 bg-gradient-to-b from-black/90 via-black/45 to-transparent opacity-100 transition">
        <div className="flex items-start justify-between gap-4">
          <div className="pointer-events-auto flex min-w-0 items-center gap-3 sm:gap-4">
            <button onClick={onBack} className="rounded-full bg-black/50 p-2 text-white transition hover:bg-black/70">
              <ArrowLeftIcon className="h-6 w-6" />
            </button>
            <div className="min-w-0">
              <h1 className="truncate text-base font-bold text-white sm:text-xl">{movie.title}</h1>
              <p className="truncate text-xs text-gray-300 sm:text-sm">
                {[episodeTitle, quality].filter(Boolean).join(' • ')}
              </p>
            </div>
          </div>

          {timeRemaining ? (
            <div className="hidden rounded-full border border-white/10 bg-black/50 px-3 py-1 text-sm text-gray-200 backdrop-blur-md sm:block">
              {timeRemaining === 'Lifetime' ? t('dashboard.lifetime_access') : `${t('movie.access_ends_in')} ${timeRemaining}`}
            </div>
          ) : null}
        </div>
      </div>

      {(isBuffering || !isReady) && !error ? (
        <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
          <Loader2Icon className="h-12 w-12 animate-spin text-white/80" />
        </div>
      ) : null}

      {error ? (
        <div className="absolute inset-0 flex items-center justify-center bg-black/70 px-6 text-center text-white">
          <div className="max-w-lg rounded-2xl border border-white/10 bg-white/10 p-6 backdrop-blur-md">
            <AlertTriangleIcon className="mx-auto mb-4 h-10 w-10 text-amber-300" />
            <h2 className="text-xl font-semibold">{t('player.playback_start_failed')}</h2>
            <p className="mt-2 text-sm text-white/70">{error}</p>
          </div>
        </div>
      ) : null}

      <div className="player-safe-bottom absolute inset-x-0 bottom-0 z-30 bg-gradient-to-t from-black/95 via-black/65 to-transparent opacity-100 transition">
        {episodeRail}

        <div className="relative mb-4 h-5">
          <div className="absolute left-0 right-0 top-2 h-1 rounded-full bg-white/20">
            <div className="h-full rounded-full bg-white/35" style={{ width: `${bufferedPercent}%` }} />
            <div className="absolute left-0 top-0 h-full rounded-full bg-accent" style={{ width: `${duration ? (currentTime / duration) * 100 : 0}%` }} />
          </div>
          <input
            aria-label={t('player.seek')}
            type="range"
            min={0}
            max={100}
            value={duration ? (currentTime / duration) * 100 : 0}
            onChange={(event) => seekToPercent(Number(event.target.value))}
            className="absolute inset-0 h-5 w-full cursor-pointer opacity-0"
          />
        </div>

        <div className="flex flex-wrap items-center justify-between gap-3 text-white">
          <div className="flex items-center gap-2">
            <button onClick={() => seekBy(-10)} className="rounded-full p-2 transition hover:bg-white/10" title={t('player.back_10')}>
              <RotateCcwIcon className="h-5 w-5" />
            </button>
            <button onClick={togglePlay} className="rounded-full bg-white p-3 text-black transition hover:bg-white/90" title={isPlaying ? t('player.pause') : t('player.play')}>
              {isPlaying ? <PauseIcon className="h-5 w-5 fill-current" /> : <PlayIcon className="ml-0.5 h-5 w-5 fill-current" />}
            </button>
            <button onClick={() => seekBy(10)} className="rounded-full p-2 transition hover:bg-white/10" title={t('player.forward_10')}>
              <RotateCwIcon className="h-5 w-5" />
            </button>
            <div className="ml-2 hidden text-sm text-white/80 sm:block">
              {formatTime(currentTime)} / {formatTime(duration)}
            </div>
          </div>

          <div className="flex items-center gap-2">
            <button onClick={toggleMute} className="rounded-full p-2 transition hover:bg-white/10" title={t('trailer.mute')}>
              {isMuted || volume === 0 ? <VolumeXIcon className="h-5 w-5" /> : volume < 0.5 ? <Volume1Icon className="h-5 w-5" /> : <Volume2Icon className="h-5 w-5" />}
            </button>
            <input
              aria-label={t('player.volume')}
              type="range"
              min={0}
              max={1}
              step={0.05}
              value={isMuted ? 0 : volume}
              onChange={(event) => setPlayerVolume(Number(event.target.value))}
              className="hidden w-24 accent-white sm:block"
            />

            <div className="relative">
              <button
                onClick={() => setSettingsPanel(settingsPanel === 'subtitles' ? null : 'subtitles')}
                className="rounded-full p-2 transition hover:bg-white/10"
                title={t('movie.subtitles')}
              >
                <CaptionsIcon className="h-5 w-5" />
              </button>
              {settingsPanel === 'subtitles' ? (
                <div className="absolute bottom-12 right-0 w-52 rounded-xl border border-white/10 bg-black/90 p-2 text-sm shadow-2xl backdrop-blur">
                  <button onClick={() => void selectSubtitle('off')} className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left hover:bg-white/10">
                    {t('player.off')} {selectedText === 'off' ? <CheckIcon className="h-4 w-4" /> : null}
                  </button>
                  {subtitleOptions.map((track) => (
                    <button
                      key={`${track.source}-${track.id}`}
                      onClick={() => void selectSubtitle(track.id)}
                      className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left hover:bg-white/10"
                    >
                      {track.label}
                      {selectedText === track.id ? <CheckIcon className="h-4 w-4" /> : null}
                    </button>
                  ))}
                </div>
              ) : null}
            </div>

            <div className="relative">
              <button
                onClick={() => setSettingsPanel(settingsPanel === 'quality' ? null : 'quality')}
                className="rounded-full p-2 transition hover:bg-white/10"
                title={t('player.quality')}
              >
                <SettingsIcon className="h-5 w-5" />
              </button>
              {settingsPanel === 'quality' ? (
                <div className="absolute bottom-12 right-0 w-52 rounded-xl border border-white/10 bg-black/90 p-2 text-sm shadow-2xl backdrop-blur">
                  <button onClick={() => selectVariant('auto')} className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left hover:bg-white/10">
                    {t('player.auto')} {selectedVariant === 'auto' ? <CheckIcon className="h-4 w-4" /> : null}
                  </button>
                  {variantTracks.map((track) => (
                    <button
                      key={track.id}
                      onClick={() => selectVariant(track)}
                      className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left hover:bg-white/10"
                    >
                      {qualityLabel(track)}
                      {selectedVariant === track.id ? <CheckIcon className="h-4 w-4" /> : null}
                    </button>
                  ))}
                </div>
              ) : null}
            </div>

            <div className="relative">
              <button
                onClick={() => setSettingsPanel(settingsPanel === 'speed' ? null : 'speed')}
                className="rounded-full px-3 py-2 text-sm transition hover:bg-white/10"
                title={t('player.speed')}
              >
                {selectedRate}x
              </button>
              {settingsPanel === 'speed' ? (
                <div className="absolute bottom-12 right-0 w-40 rounded-xl border border-white/10 bg-black/90 p-2 text-sm shadow-2xl backdrop-blur">
                  {RATES.map((rate) => (
                    <button
                      key={rate}
                      onClick={() => setPlaybackRate(rate)}
                      className="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left hover:bg-white/10"
                    >
                      {rate}x
                      {selectedRate === rate ? <CheckIcon className="h-4 w-4" /> : null}
                    </button>
                  ))}
                </div>
              ) : null}
            </div>

            {episodeToggle}

            <button onClick={enterPictureInPicture} className="hidden rounded-full p-2 transition hover:bg-white/10 sm:block" title={t('player.picture_in_picture')}>
              <PictureInPicture2Icon className="h-5 w-5" />
            </button>
            <button onClick={toggleFullscreen} className="rounded-full p-2 transition hover:bg-white/10" title={t('player.fullscreen')}>
              {isFullscreen ? <MinimizeIcon className="h-5 w-5" /> : <MaximizeIcon className="h-5 w-5" />}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
