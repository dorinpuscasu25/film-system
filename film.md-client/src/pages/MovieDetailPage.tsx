import React, { useEffect, useMemo, useRef, useState } from "react";
import { Link, useParams, useNavigate } from "react-router-dom";
import { motion, AnimatePresence } from "framer-motion";
import {
  PlayIcon,
  Share2Icon,
  StarIcon,
  ClockIcon,
  HeartIcon,
  InfoIcon,
  XIcon,
} from "lucide-react";
import { useWallet } from "../contexts/WalletContext";
import { useAuth } from "../contexts/AuthContext";
import { useLanguage } from "../contexts/LanguageContext";
import { Tabs } from "../components/Tabs";
import { MovieDescription } from "../components/MovieDescription";
import { ReviewCard } from "../components/ReviewCard";
import { StarRating } from "../components/StarRating";
import { PurchaseModal } from "../components/PurchaseModal";
import { Carousel } from "../components/Carousel";
import { UniversalVideoPlayer } from "../components/UniversalVideoPlayer";
import {
  fetchContentReviews,
  getCatalogPage,
  getContentDetail,
  StorefrontRequestError,
  type StorefrontErrorCode,
} from "../lib/storefront";
import {
  blockStorefrontUser,
  deleteStorefrontReview,
  fetchStorefrontRecommendations,
  reportStorefrontReview,
  ReviewReportReason,
  submitStorefrontReview,
} from "../lib/session";
import { applyMovieSeo, movieShareDescription, movieSharePreviewUrl } from "../lib/seo";
import { imageSrcSet, resizedImageUrl } from "../lib/images";
import { Movie, Review } from "../types";
import { formatCompactDuration, formatRuntimeMinutes, type SupportedLocale } from "../lib/time";

function formatCountdown(targetDate: string | undefined, liveLabel: string, locale: SupportedLocale) {
  if (!targetDate) {
    return null;
  }

  const now = Date.now();
  const target = new Date(targetDate).getTime();
  const diff = target - now;

  if (diff <= 0) {
    return liveLabel;
  }

  const totalMinutes = Math.floor(diff / 60000);
  const days = Math.floor(totalMinutes / (60 * 24));
  const hours = Math.floor((totalMinutes % (60 * 24)) / 60);
  const minutes = totalMinutes % 60;

  if (days > 0) {
    return formatCompactDuration({ days, hours, minutes }, locale);
  }

  return formatCompactDuration({ hours, minutes }, locale);
}

function contentTypeLabel(movie: Movie, t: (key: string) => string) {
  if (movie.typeLabel) {
    return movie.typeLabel;
  }

  return t(`content_types.${movie.type}`) || movie.type;
}

function comparableLabel(value: string) {
  return value
    .normalize("NFD")
    .replace(/\p{Diacritic}/gu, "")
    .trim()
    .toLowerCase();
}

function formatRuntime(minutes: number | undefined, locale: SupportedLocale) {
  if (!minutes || minutes <= 0) {
    return null;
  }

  return formatRuntimeMinutes(minutes, locale);
}

const AGE_RATING_DETAILS: Record<string, { code: string; translationKey: string }> = {
  AG: { code: "A.G.", translationKey: "AG" },
  "A.G.": { code: "A.G.", translationKey: "AG" },
  "A.P.-12": { code: "A.P.-12", translationKey: "AP12" },
  "AP-12": { code: "A.P.-12", translationKey: "AP12" },
  N12: { code: "A.P.-12", translationKey: "AP12" },
  "N-12": { code: "A.P.-12", translationKey: "AP12" },
  "12+": { code: "A.P.-12", translationKey: "AP12" },
  "N-15": { code: "N-15", translationKey: "N15" },
  "15+": { code: "N-15", translationKey: "N15" },
  "I.M.-18": { code: "I.M.-18", translationKey: "IM18" },
  "18+": { code: "I.M.-18", translationKey: "IM18" },
  "I.M.-18-XXX": { code: "I.M.-18-XXX", translationKey: "IM18XXX" },
  IC: { code: "I.C.", translationKey: "IC" },
  "I.C.": { code: "I.C.", translationKey: "IC" },
};

function AgeRatingBadge({ ageRating, fallbackLabel }: { ageRating: string; fallbackLabel?: string }) {
  const { t } = useLanguage();
  const [isOpen, setIsOpen] = useState(false);
  const containerRef = useRef<HTMLSpanElement | null>(null);
  const pointerTypeRef = useRef<string>("");
  const details = AGE_RATING_DETAILS[ageRating.trim().toUpperCase()];

  useEffect(() => {
    if (!isOpen) return;

    const handlePointerDown = (event: PointerEvent) => {
      if (!containerRef.current?.contains(event.target as Node)) setIsOpen(false);
    };
    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") setIsOpen(false);
    };

    document.addEventListener("pointerdown", handlePointerDown, true);
    document.addEventListener("keydown", handleKeyDown);
    return () => {
      document.removeEventListener("pointerdown", handlePointerDown, true);
      document.removeEventListener("keydown", handleKeyDown);
    };
  }, [isOpen]);

  if (!details) return <>{fallbackLabel || ageRating}</>;

  const description = t(`movie.age_ratings.${details.translationKey}`);
  const tooltipId = `age-rating-${details.translationKey.toLowerCase()}`;

  return (
    <span
      ref={containerRef}
      className="relative inline-flex"
      onMouseEnter={() => setIsOpen(true)}
      onMouseLeave={() => setIsOpen(false)}
    >
      <button
        type="button"
        className="inline-flex min-h-7 items-center gap-1 rounded-md border border-white/15 bg-white/5 px-2 text-sm font-bold text-white transition hover:border-white/35 hover:bg-white/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
        aria-expanded={isOpen}
        aria-describedby={isOpen ? tooltipId : undefined}
        aria-label={`${details.code}: ${description}`}
        title={description}
        onPointerDown={(event) => {
          pointerTypeRef.current = event.pointerType;
        }}
        onClick={() => {
          if (pointerTypeRef.current === "touch") {
            setIsOpen((value) => !value);
            return;
          }

          setIsOpen(true);
        }}
        onFocus={() => setIsOpen(true)}
        onBlur={(event) => {
          if (!containerRef.current?.contains(event.relatedTarget as Node | null)) setIsOpen(false);
        }}
      >
        {details.code}
        <InfoIcon className="h-3.5 w-3.5 text-gray-400" aria-hidden="true" />
      </button>
      {isOpen ? (
        <span
          id={tooltipId}
          role="tooltip"
          className="fixed bottom-4 left-4 right-4 z-[60] w-auto rounded-lg border border-white/15 bg-neutral-950 px-3 py-2.5 text-left text-xs font-normal leading-relaxed text-gray-200 shadow-2xl shadow-black/60 sm:absolute sm:bottom-auto sm:left-auto sm:right-0 sm:top-full sm:z-30 sm:mt-2 sm:w-[min(18rem,calc(100vw-2rem))]"
        >
          <strong className="mb-1 block text-sm text-white">{details.code}</strong>
          {description}
        </span>
      ) : null}
    </span>
  );
}

function formatLocaleList(locales: string[] | undefined, displayLocale: string) {
  const uniqueLocales = Array.from(new Set((locales ?? []).map((locale) => locale.trim().toLowerCase()).filter(Boolean)));

  if (uniqueLocales.length === 0) {
    return null;
  }

  const displayNames =
    typeof Intl !== "undefined" && "DisplayNames" in Intl
      ? new Intl.DisplayNames([displayLocale], { type: "language" })
      : null;

  return uniqueLocales
    .map((locale) => displayNames?.of(locale) ?? locale.toUpperCase())
    .join(", ");
}

function shareUrlFor(platform: string, url: string, title: string, description: string) {
  const encodedUrl = encodeURIComponent(url);
  const encodedTitle = encodeURIComponent(title);
  const encodedText = encodeURIComponent(description || title);

  switch (platform) {
    case "facebook":
      return `https://www.facebook.com/sharer/sharer.php?u=${encodedUrl}`;
    case "x":
      return `https://twitter.com/intent/tweet?url=${encodedUrl}&text=${encodedTitle}`;
    case "whatsapp":
      return `https://wa.me/?text=${encodedTitle}%20${encodedUrl}`;
    case "telegram":
      return `https://t.me/share/url?url=${encodedUrl}&text=${encodedTitle}`;
    case "email":
      return `mailto:?subject=${encodedTitle}&body=${encodedText}%0A%0A${encodedUrl}`;
    default:
      return url;
  }
}

async function copyText(value: string) {
  if (navigator.clipboard) {
    await navigator.clipboard.writeText(value);
    return;
  }

  const textarea = document.createElement("textarea");
  textarea.value = value;
  textarea.style.position = "fixed";
  textarea.style.opacity = "0";
  document.body.appendChild(textarea);
  textarea.select();
  document.execCommand("copy");
  textarea.remove();
}

export function MovieDetailPage() {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const { hasAccess, getTimeRemaining, toggleFavorite, isFavorite, purchases } = useWallet();
  const { isAuthenticated, openAuthModal, isLoading: isAuthLoading, user, activeProfile } = useAuth();
  const userId = user?.id;
  const { currentLanguage, t } = useLanguage();
  const [activeTab, setActiveTab] = useState("description");
  const [isPurchaseModalOpen, setIsPurchaseModalOpen] = useState(false);
  const [showTrailerModal, setShowTrailerModal] = useState(false);
  const [activeVideoId, setActiveVideoId] = useState<string | null>(null);
  const [activeGalleryIndex, setActiveGalleryIndex] = useState<number | null>(null);
  const [isShareOpen, setIsShareOpen] = useState(false);
  const [shareMenuStyle, setShareMenuStyle] = useState<React.CSSProperties>();
  const [shareMessage, setShareMessage] = useState<string | null>(null);
  const [activeSeason, setActiveSeason] = useState(1);
  const [movie, setMovie] = useState<Movie | null>(null);
  const [catalog, setCatalog] = useState<Movie[]>([]);
  const [recommendedSlugs, setRecommendedSlugs] = useState<string[]>([]);
  const [reviews, setReviews] = useState<Review[]>([]);
  const [reviewsSummary, setReviewsSummary] = useState({ count: 0, averageRating: 0 });
  const [isReviewsLoading, setIsReviewsLoading] = useState(false);
  const [reviewRating, setReviewRating] = useState(5);
  const [reviewComment, setReviewComment] = useState("");
  const [isReviewSubmitting, setIsReviewSubmitting] = useState(false);
  const [deletingReviewId, setDeletingReviewId] = useState<string | null>(null);
  const [reviewError, setReviewError] = useState<string | null>(null);
  const [moderationNotice, setModerationNotice] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [errorCode, setErrorCode] = useState<StorefrontErrorCode | null>(null);
  const shareMenuRef = useRef<HTMLDivElement | null>(null);
  const shareButtonRef = useRef<HTMLButtonElement | null>(null);
  const reviewTextareaRef = useRef<HTMLTextAreaElement | null>(null);

  useEffect(() => {
    window.scrollTo(0, 0);
  }, [id]);

  useEffect(() => {
    if (!isShareOpen) {
      setShareMenuStyle(undefined);
      return;
    }

    const updateShareMenuPosition = () => {
      if (window.innerWidth < 640 || !shareButtonRef.current) {
        setShareMenuStyle(undefined);
        return;
      }

      const trigger = shareButtonRef.current.getBoundingClientRect();
      const viewportMargin = 16;
      const headerClearance = 72;
      const gap = 8;
      const spaceBelow = window.innerHeight - trigger.bottom - viewportMargin - gap;
      const spaceAbove = trigger.top - headerClearance - gap;
      const openBelow = spaceBelow >= spaceAbove;
      const availableHeight = Math.max(96, openBelow ? spaceBelow : spaceAbove);

      setShareMenuStyle({
        position: "fixed",
        top: openBelow ? trigger.bottom + gap : undefined,
        bottom: openBelow ? undefined : window.innerHeight - trigger.top + gap,
        right: Math.max(viewportMargin, window.innerWidth - trigger.right),
        maxHeight: Math.min(448, availableHeight),
      });
    };

    updateShareMenuPosition();
    window.addEventListener("resize", updateShareMenuPosition);
    window.addEventListener("scroll", updateShareMenuPosition, true);

    const handlePointerDown = (event: PointerEvent) => {
      if (shareMenuRef.current?.contains(event.target as Node)) {
        return;
      }

      setIsShareOpen(false);
    };

    window.addEventListener("pointerdown", handlePointerDown);

    return () => {
      window.removeEventListener("pointerdown", handlePointerDown);
      window.removeEventListener("resize", updateShareMenuPosition);
      window.removeEventListener("scroll", updateShareMenuPosition, true);
    };
  }, [isShareOpen]);

  useEffect(() => {
    if (!id) {
      return;
    }

    let active = true;

    async function loadMovie() {
      setIsLoading(true);
      setError(null);
      setErrorCode(null);

      try {
        const detail = await getContentDetail(currentLanguage.code, id);

        if (!active) {
          return;
        }

        setMovie(detail);
        setRecommendedSlugs([]);
        setActiveSeason(detail.seasonsData?.[0]?.seasonNumber ?? 1);

        try {
          const relatedContent = await getCatalogPage(currentLanguage.code, {
            page: 1,
            pageSize: 24,
          });

          if (active) {
            setCatalog(relatedContent.items);
          }
        } catch {
          if (active) {
            setCatalog([]);
          }
        }
      } catch (loadError) {
        if (!active) {
          return;
        }

        if (loadError instanceof StorefrontRequestError) {
          setErrorCode(loadError.code);
          setError(loadError.message);
        } else {
          setError(loadError instanceof Error ? loadError.message : "Nu am putut încărca titlul.");
        }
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
  }, [currentLanguage.code, id]);

  useEffect(() => {
    if (movie) {
      void applyMovieSeo(movie, currentLanguage.code);
    }
  }, [currentLanguage.code, movie]);

  useEffect(() => {
    if (!id || !isAuthenticated) {
      setRecommendedSlugs([]);
      return;
    }

    let active = true;

    async function loadRecommendations() {
      try {
        const response = await fetchStorefrontRecommendations(id, currentLanguage.code);
        if (!active) {
          return;
        }

        setRecommendedSlugs((response.items ?? []).map((item) => item.slug));
      } catch {
        if (active) {
          setRecommendedSlugs([]);
        }
      }
    }

    void loadRecommendations();

    return () => {
      active = false;
    };
  }, [currentLanguage.code, id, isAuthenticated]);

  useEffect(() => {
    if (!id) {
      return;
    }

    let active = true;

    async function loadReviews() {
      setIsReviewsLoading(true);
      setReviews([]);
      setReviewsSummary({ count: 0, averageRating: 0 });
      try {
        const response = await fetchContentReviews(id);
        if (!active) {
          return;
        }

        const mappedReviews = response.items.map((review) => ({
          id: String(review.id),
          contentId: String(review.content_id),
          userId: String(review.user_id),
          userName: review.user_name,
          userAvatar: review.user_avatar,
          rating: review.rating,
          comment: review.comment,
          date: review.created_at,
        }));

        setReviews(mappedReviews);
        setReviewsSummary({
          count: response.summary.count,
          averageRating: response.summary.average_rating,
        });

        const ownReview = userId
          ? mappedReviews.find((review) => review.userId === userId)
          : undefined;

        if (ownReview) {
          setReviewRating(ownReview.rating);
          setReviewComment(ownReview.comment);
        } else {
          setReviewRating(5);
          setReviewComment("");
        }
      } catch {
        if (active) {
          setReviews([]);
          setReviewsSummary({ count: 0, averageRating: 0 });
        }
      } finally {
        if (active) {
          setIsReviewsLoading(false);
        }
      }
    }

    void loadReviews();

    return () => {
      active = false;
    };
  }, [id, userId]);

  useEffect(() => {
    setReviewRating(5);
    setReviewComment("");
    setReviewError(null);
  }, [id, userId]);

  const relatedMovies = useMemo(() => {
    if (!movie) {
      return [];
    }

    if (recommendedSlugs.length > 0) {
      const recommendedSet = new Set(recommendedSlugs);
      const recommendedItems = catalog.filter((item) => item.id !== movie.id && recommendedSet.has(item.id));
      if (recommendedItems.length > 0) {
        return recommendedItems;
      }
    }

    return catalog.filter(
      (item) => item.id !== movie.id && item.genres.some((genre) => movie.genres.includes(genre)),
    );
  }, [catalog, movie, recommendedSlugs]);

  if (isLoading) {
    return (
      <div className="flex min-h-[70vh] items-center justify-center bg-background text-gray-400">
        {t("common.loading_title")}
      </div>
    );
  }

  if (error || !movie) {
    const isUnavailable = errorCode === "content_not_currently_available"
      || errorCode === "playback_source_missing"
      || errorCode === "territory_restricted";
    const errorMessage = errorCode === "territory_restricted"
      ? t("movie.territory_restricted")
      : errorCode === "playback_source_missing"
        ? t("movie.playback_source_missing")
        : errorCode === "content_not_currently_available" || errorCode === "not_found"
          ? t("movie.not_available")
          : error ?? t("movie.not_available");

    return (
      <div className="min-h-screen bg-background px-4 pt-32 pb-20">
        <div className="mx-auto max-w-3xl rounded-2xl border border-white/10 bg-surface p-8 text-center">
          <h1 className="mb-3 text-2xl font-bold text-white">
            {isUnavailable ? t("movie.unavailable_title") : t("movie.not_found")}
          </h1>
          <p className="text-gray-400">{errorMessage}</p>
        </div>
      </div>
    );
  }

  const access = isAuthenticated && hasAccess(movie.id);
  const timeRemaining = access ? getTimeRemaining(movie.id) : null;
  const awaitingActivation = purchases.some((purchase) => purchase.movieId === movie.id && purchase.activationDeadlineAt && !purchase.activatedAt);
  const isFav = isFavorite(movie.id);
  const priceFrom = movie.offers && movie.offers.length > 0
    ? Math.min(...movie.offers.map((offer) => offer.price))
    : movie.price;
  const videos = movie.videos?.filter((video) => video.videoUrl?.trim()) ?? [];
  const primaryVideo = videos.find((video) => video.isPrimary) || videos[0];
  const activeVideo = videos.find((video) => video.id === activeVideoId) || primaryVideo;
  const galleryImages = movie.previewImages ?? [];
  const activeGalleryImage = activeGalleryIndex !== null ? galleryImages[activeGalleryIndex] : null;
  const premiereCountdown = formatCountdown(movie.premiereEvent?.startsAt, t("movie.now_live"), currentLanguage.code);
  const seasonsData = movie.seasonsData && movie.seasonsData.length > 0
    ? movie.seasonsData
    : movie.type === "series"
      ? [{
          id: `${movie.id}-season-1`,
          seasonNumber: 1,
          title: t("movie.season", { number: 1 }),
          episodes: Array.from({ length: movie.episodes || 0 }).map((_, index) => ({
            id: `ep-${index + 1}`,
            episodeNumber: index + 1,
            title: t("movie.episode", { number: index + 1 }),
            runtimeMinutes: 45,
            thumbnailUrl: movie.backdropUrl,
            videoUrl: movie.trailerUrl,
          })),
        }]
      : [];

  const handleBuyAccess = () => {
    if (!isAuthenticated) {
      openAuthModal();
      return;
    }

    if (priceFrom === 0) {
      navigate(`/watch/${movie.id}`);
      return;
    }

    setIsPurchaseModalOpen(true);
  };

  const handleWatch = () => {
    if (!isAuthenticated) {
      openAuthModal();
      return;
    }

    navigate(`/watch/${movie.id}`);
  };

  const handleFavorite = () => {
    if (!isAuthenticated) {
      openAuthModal();
      return;
    }

    void toggleFavorite(movie.id);
  };

  const openTrailer = (videoId?: string) => {
    if (!primaryVideo) {
      return;
    }

    setActiveVideoId(videoId ?? primaryVideo?.id ?? null);
    setShowTrailerModal(true);
  };

  const handleShare = async (platform: string) => {
    const shareUrl = movie.canonicalUrl || window.location.href;
    const usesServerPreview = ["facebook", "whatsapp", "telegram", "x"].includes(platform);
    const platformShareUrl = usesServerPreview ? movieSharePreviewUrl(movie, currentLanguage.code) : shareUrl;
    const description = movieShareDescription(movie);

    if (platform === "native") {
      if (navigator.share) {
        await navigator.share({
          title: movie.title,
          text: description,
          url: shareUrl,
        });
        setIsShareOpen(false);
        return;
      }

      platform = "copy";
    }

    if (platform === "copy" || platform === "instagram" || platform === "tiktok") {
      await copyText(shareUrl);
      setShareMessage(platform === "copy" ? t("share.copied") : t("share.app_copied"));
      setTimeout(() => setShareMessage(null), 2200);
      setIsShareOpen(false);
      return;
    }

    window.open(shareUrlFor(platform, platformShareUrl, movie.title, description), "_blank", "noopener,noreferrer");
    setIsShareOpen(false);
  };

  const handleSubmitReview = async () => {
    if (!id) {
      return;
    }

    if (!isAuthenticated) {
      openAuthModal();
      return;
    }

    if (reviewComment.trim().length < 3) {
      setReviewError(t("movie.review_min_error"));
      return;
    }

    setIsReviewSubmitting(true);
    setReviewError(null);

    try {
      const response = await submitStorefrontReview(id, {
        rating: reviewRating,
        comment: reviewComment.trim(),
        locale: currentLanguage.code,
        accountProfileId: activeProfile?.id ?? null,
      });

      const nextReview: Review = {
        id: String(response.review.id),
        contentId: String(response.review.content_id),
        userId: String(response.review.user_id),
        userName: response.review.user_name,
        userAvatar: response.review.user_avatar,
        rating: response.review.rating,
        comment: response.review.comment,
        date: response.review.created_at,
      };

      setReviews((current) => {
        const withoutMine = current.filter((review) => review.id !== nextReview.id);
        return [nextReview, ...withoutMine];
      });
      setReviewsSummary({
        count: response.summary.count,
        averageRating: response.summary.average_rating,
      });
      setReviewRating(nextReview.rating);
      setReviewComment(nextReview.comment);
    } catch (submitError) {
      setReviewError(submitError instanceof Error ? submitError.message : t("movie.review_save_error"));
    } finally {
      setIsReviewSubmitting(false);
    }
  };

  const handleDeleteReview = async (review: Review) => {
    if (!id || !window.confirm(t("movie.review_delete_confirm"))) {
      return;
    }

    setDeletingReviewId(review.id);
    setReviewError(null);

    try {
      const response = await deleteStorefrontReview(id, review.id);
      setReviews((current) => current.filter((item) => item.id !== review.id));
      setReviewsSummary({
        count: response.summary.count,
        averageRating: response.summary.average_rating,
      });
      setReviewComment("");
      setReviewRating(5);
    } catch (deleteError) {
      setReviewError(deleteError instanceof Error ? deleteError.message : t("movie.review_delete_error"));
    } finally {
      setDeletingReviewId(null);
    }
  };

  /** Moderation: the report hides the review for the reporter at once; the team checks it. */
  const handleReportReview = async (review: Review, reason: ReviewReportReason) => {
    if (!isAuthenticated) {
      openAuthModal();
      return;
    }
    if (!id) {
      return;
    }
    setReviewError(null);
    try {
      await reportStorefrontReview(id, review.id, reason);
      setReviews((current) => current.filter((item) => item.id !== review.id));
      setModerationNotice(t("movie.review_reported"));
    } catch (reportError) {
      setReviewError(reportError instanceof Error ? reportError.message : t("movie.review_report_failed"));
    }
  };

  const handleBlockAuthor = async (review: Review) => {
    if (!isAuthenticated) {
      openAuthModal();
      return;
    }
    if (!window.confirm(t("movie.review_block_confirm", { name: review.userName }))) {
      return;
    }
    setReviewError(null);
    try {
      await blockStorefrontUser(review.userId);
      setReviews((current) => current.filter((item) => item.userId !== review.userId));
      setModerationNotice(t("movie.review_blocked", { name: review.userName }));
    } catch (blockError) {
      setReviewError(blockError instanceof Error ? blockError.message : t("movie.review_report_failed"));
    }
  };

  const handleEditReview = (review: Review) => {
    setReviewRating(review.rating);
    setReviewComment(review.comment);
    setReviewError(null);

    window.requestAnimationFrame(() => {
      reviewTextareaRef.current?.scrollIntoView({ behavior: "smooth", block: "center" });
      reviewTextareaRef.current?.focus({ preventScroll: true });
    });
  };

  const tabs = [
    { id: "description", label: t("movie.description") },
    ...(movie.type === "series" ? [{ id: "episodes", label: t("movie.episodes") }] : []),
    ...(galleryImages.length > 0 ? [{ id: "gallery", label: t("movie.gallery") }] : []),
    { id: "cast", label: t("movie.cast_crew") },
    ...(videos.length > 0 ? [{ id: "trailers", label: t("movie.trailers_extras") }] : []),
    { id: "reviews", label: t("movie.reviews") },
  ];

  const currentSeason = seasonsData.find((season) => season.seasonNumber === activeSeason) || seasonsData[0];
  const runtimeLabel = formatRuntime(movie.runtimeMinutes, currentLanguage.code);
  const ownReview = userId ? reviews.find((review) => String(review.userId) === String(userId)) : undefined;
  const audioLabel = formatLocaleList(movie.audioLocales, currentLanguage.code);
  const subtitleLabel = formatLocaleList(movie.subtitleLocales, currentLanguage.code);
  const typeLabel = contentTypeLabel(movie, t);
  const typeComparableLabel = comparableLabel(typeLabel);
  // Each genre opens the catalog filtered on it: by slug when the API sends one, else by name.
  const genreLinks = (movie.genreLinks && movie.genreLinks.length > 0
    ? movie.genreLinks
    : movie.genres.map((genre) => ({ slug: genre, label: genre })))
    .filter((genre, index, all) => all.findIndex((other) => other.label === genre.label) === index)
    .filter((genre) => comparableLabel(genre.label) !== typeComparableLabel);
  const movieFacts = [
    runtimeLabel ? { label: t("movie.duration"), value: runtimeLabel } : null,
    movie.ageRating
      ? {
          label: t("movie.age_rating"),
          value: <AgeRatingBadge ageRating={movie.ageRating} fallbackLabel={movie.ageRatingLabel} />,
        }
      : null,
    movie.country ? { label: t("movie.production_countries"), value: movie.country } : null,
    audioLabel ? { label: t("movie.audio_languages"), value: audioLabel } : null,
    subtitleLabel ? { label: t("movie.subtitles"), value: subtitleLabel } : null,
  ].filter((item): item is { label: string; value: React.ReactNode } => item !== null);

  return (
    <div className="min-h-screen bg-background pb-20">
      <div className="group relative h-[62vh] min-h-[520px] w-full md:h-[70vh]">
        <div className="absolute inset-0">
          <img
            src={resizedImageUrl(movie.backdropUrl, { width: 1440, height: 810 })}
            srcSet={imageSrcSet(movie.backdropUrl, [
              { width: 960, height: 540, descriptor: "960w" },
              { width: 1440, height: 810, descriptor: "1440w" },
              { width: 1920, height: 1080, descriptor: "1920w" },
            ])}
            sizes="100vw"
            alt={movie.title}
            className="h-full w-full object-cover opacity-60"
            decoding="async"
            fetchPriority="high"
          />
          <div className="absolute inset-0 bg-gradient-to-t from-background via-background/80 to-transparent" />
        </div>

        {primaryVideo ? (
          <div className="absolute inset-0 z-10 flex items-center justify-center">
            <button
              onClick={() => openTrailer()}
              className="flex h-20 w-20 scale-90 items-center justify-center rounded-full border border-white/20 bg-white/10 opacity-0 backdrop-blur-md transition-all duration-300 group-hover:scale-100 group-hover:opacity-100 hover:bg-accent/90"
            >
              <PlayIcon className="ml-1 h-8 w-8 fill-current text-white" />
            </button>
          </div>
        ) : null}
      </div>

      <div className="container relative z-20 mx-auto -mt-56 px-4 md:-mt-64 md:px-8">
        <div className="flex flex-col gap-8 md:flex-row">
          <motion.div
            initial={{ opacity: 0, y: 20 }}
            animate={{ opacity: 1, y: 0 }}
            className="hidden w-64 flex-shrink-0 md:block"
          >
            <img
              src={resizedImageUrl(movie.posterUrl, { width: 480, height: 720 })}
              srcSet={imageSrcSet(movie.posterUrl, [
                { width: 320, height: 480, descriptor: "320w" },
                { width: 480, height: 720, descriptor: "480w" },
              ])}
              sizes="256px"
              alt={movie.title}
              className="w-full rounded-xl border border-white/10 shadow-2xl"
              decoding="async"
              fetchPriority="high"
            />
          </motion.div>

          <motion.div
            initial={{ opacity: 0, y: 20 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ delay: 0.1 }}
            className="flex-1 pt-6 md:pt-32"
          >
            <h1 className="mb-3 text-3xl font-bold leading-tight text-white sm:text-4xl md:text-5xl">{movie.title}</h1>
            {movie.tagline ? (
              <p className="mb-4 max-w-3xl text-lg font-semibold leading-snug text-white sm:text-xl md:text-2xl">
                {movie.tagline}
              </p>
            ) : null}
            {movie.originalTitle && movie.originalTitle.trim().toLowerCase() !== movie.title.trim().toLowerCase() ? (
              <p className="mb-6 text-gray-400">{t("movie.original_title", { title: movie.originalTitle })}</p>
            ) : null}

            <div className="mb-5 flex flex-wrap items-center gap-3 sm:mb-8 sm:gap-4">
              {movie.rating > 0 ? (
                <div className="flex items-center space-x-1 rounded-full bg-surfaceHover px-3 py-1 text-sm">
                  <StarIcon className="h-4 w-4 fill-current text-accentGold" />
                  <span className="font-bold text-white">{movie.rating.toFixed(1)}</span>
                  <span className="text-gray-400">IMDb</span>
                </div>
              ) : null}
              <span className="text-gray-300">{movie.year}</span>
              <span className="text-gray-500">•</span>
              <Link
                to={`/search?type=${encodeURIComponent(movie.type)}`}
                className="text-gray-300 underline-offset-4 transition-colors hover:text-white hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
              >
                {typeLabel}
              </Link>
              {genreLinks.length > 0 ? (
                <>
                  <span className="text-gray-500">•</span>
                  <div className="flex flex-wrap gap-2">
                    {genreLinks.map((genre) => (
                      <Link
                        key={genre.slug}
                        to={`/search?genre=${encodeURIComponent(genre.slug)}`}
                        className="rounded border border-white/20 px-2 py-0.5 text-sm text-gray-300 transition-colors hover:border-white/60 hover:bg-white/10 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
                      >
                        {genre.label}
                      </Link>
                    ))}
                  </div>
                </>
              ) : null}
            </div>

            <div className="mb-6 flex items-stretch gap-3 sm:mb-8 sm:flex-wrap sm:items-center sm:gap-4">
              {access ? (
                <div className="flex min-w-0 flex-1 flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
                  <button
                    onClick={handleWatch}
                    className="flex min-h-12 w-full items-center justify-center gap-2 rounded-lg bg-accent px-5 py-3 font-bold text-white transition-colors hover:bg-red-700 sm:w-auto sm:px-8"
                  >
                    <PlayIcon className="h-5 w-5 fill-current" />
                    <span>{t("common.watch_now")}</span>
                  </button>
                  {timeRemaining ? (
                    <div className="flex items-center gap-2 rounded-lg border border-white/10 bg-surface px-4 py-2 text-sm text-gray-400">
                      <ClockIcon className="h-4 w-4" />
                      <span>
                        {awaitingActivation ? "" : timeRemaining === "Lifetime" ? t("movie.access") : t("movie.access_ends_in")}{" "}
                        <strong className="text-white">{timeRemaining}</strong>
                      </span>
                    </div>
                  ) : null}
                </div>
              ) : (
                <button
                  onClick={handleBuyAccess}
                  className="flex min-h-12 min-w-0 flex-1 items-center justify-center gap-2 rounded-lg bg-accent px-5 py-3 font-bold text-white transition-colors hover:bg-red-700 sm:flex-none sm:px-8"
                >
                  <PlayIcon className="h-5 w-5 shrink-0 fill-current" />
                  <span className="truncate">{priceFrom === 0 ? t("common.watch_free") : `${t("common.buy_access")} - ${priceFrom} MDL`}</span>
                </button>
              )}

              <button
                onClick={handleFavorite}
                className={`flex h-12 w-12 shrink-0 items-center justify-center rounded-lg border transition-colors ${isFav ? "border-accent bg-accent/20 text-accent" : "border-white/10 bg-surfaceHover text-white hover:bg-white/10"}`}
              >
                <HeartIcon className={`h-6 w-6 ${isFav ? "fill-current" : ""}`} />
              </button>
              <div className="relative shrink-0" ref={shareMenuRef}>
                <button
                  ref={shareButtonRef}
                  onClick={() => setIsShareOpen((current) => !current)}
                  className="flex h-12 w-12 items-center justify-center rounded-lg border border-white/10 bg-surfaceHover text-white transition-colors hover:bg-white/10"
                  aria-label={t("share.label")}
                  aria-expanded={isShareOpen}
                  aria-controls="movie-share-menu"
                >
                  <Share2Icon className="h-5 w-5" />
                </button>
                {isShareOpen ? (
                  <div
                    id="movie-share-menu"
                    className="fixed inset-x-4 bottom-4 z-[60] max-h-[min(70dvh,28rem)] overflow-y-auto rounded-2xl border border-white/10 bg-surface/95 p-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] text-sm text-white shadow-2xl backdrop-blur sm:inset-x-auto sm:bottom-auto sm:top-auto sm:z-30 sm:w-64 sm:rounded-xl"
                    role="menu"
                    style={shareMenuStyle}
                  >
                    {[
                      ["native", t("share.native")],
                      ["facebook", "Facebook"],
                      ["instagram", "Instagram"],
                      ["tiktok", "TikTok"],
                      ["whatsapp", "WhatsApp"],
                      ["telegram", "Telegram"],
                      ["x", "X"],
                      ["email", "Email"],
                      ["copy", t("share.copy")],
                    ].map(([platform, label]) => (
                      <button
                        key={platform}
                        onClick={() => void handleShare(platform)}
                        className="flex min-h-11 w-full items-center justify-between rounded-lg px-3 py-2 text-left transition hover:bg-white/10 focus-visible:bg-white/10 focus-visible:outline-none"
                        role="menuitem"
                      >
                        <span>{label}</span>
                      </button>
                    ))}
                  </div>
                ) : null}
                {shareMessage ? (
                  <div className="fixed bottom-4 left-1/2 z-[70] max-w-[calc(100vw-2rem)] -translate-x-1/2 whitespace-nowrap rounded-lg bg-white px-3 py-2 text-xs font-medium text-black sm:absolute sm:bottom-auto sm:left-auto sm:right-0 sm:top-14 sm:z-20 sm:translate-x-0">
                    {shareMessage}
                  </div>
                ) : null}
              </div>
            </div>

            {movieFacts.length > 0 ? (
              <dl className="mb-6 grid max-w-4xl grid-cols-2 gap-2 sm:mb-8 sm:grid-cols-2 sm:gap-3 xl:grid-cols-5">
                {movieFacts.map((item) => (
                  <div key={item.label} className="rounded-lg border border-white/10 bg-surface/70 px-3 py-2.5 sm:px-4 sm:py-3">
                    <dt className="text-[11px] font-semibold uppercase text-gray-500 sm:text-xs">{item.label}</dt>
                    <dd className="mt-1 break-words text-sm font-semibold text-white">{item.value}</dd>
                  </div>
                ))}
              </dl>
            ) : null}

            {movie.premiereEvent ? (
              <div className="mb-8 rounded-2xl border border-amber-400/20 bg-amber-400/10 p-4 text-amber-50">
                <p className="text-xs font-semibold uppercase tracking-[0.25em] text-amber-200">{t("movie.digital_premiere")}</p>
                <p className="mt-2 text-lg font-semibold">{movie.premiereEvent.title}</p>
                <p className="mt-1 text-sm text-amber-100/80">
                  {t("movie.starts_at", { date: new Date(movie.premiereEvent.startsAt).toLocaleString() })}
                </p>
                {premiereCountdown ? (
                  <p className="mt-3 inline-flex rounded-full border border-amber-200/20 bg-black/20 px-3 py-1 text-sm font-medium">
                    {premiereCountdown}
                  </p>
                ) : null}
              </div>
            ) : null}

            <div className="mb-12">
              <Tabs tabs={tabs} activeTab={activeTab} onTabChange={setActiveTab} />

              <div className="mt-8 min-h-[200px]">
                {activeTab === "description" ? <MovieDescription movie={movie} /> : null}

                {activeTab === "episodes" && movie.type === "series" ? (
                  <motion.div initial={{ opacity: 0 }} animate={{ opacity: 1 }}>
                    <div className="mb-8 flex space-x-6 border-b border-white/10">
                      {seasonsData.map((season) => (
                        <button
                          key={season.id}
                          onClick={() => setActiveSeason(season.seasonNumber)}
                          className={`relative pb-4 text-lg font-bold ${activeSeason === season.seasonNumber ? "text-white" : "text-gray-500 hover:text-gray-300"}`}
                        >
                          {(season.title || t("movie.season", { number: season.seasonNumber })).toUpperCase()}
                          {activeSeason === season.seasonNumber ? (
                            <motion.div layoutId="seasonTab" className="absolute bottom-0 left-0 right-0 h-0.5 bg-accent" />
                          ) : null}
                        </button>
                      ))}
                    </div>

                    <div className="grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-3">
                      {(currentSeason?.episodes || []).map((episode, index) => (
                        <div
                          key={episode.id}
                          className="group cursor-pointer"
                          onClick={() => {
                            if (isAuthLoading) {
                              return;
                            }

                            if (!isAuthenticated) {
                              openAuthModal();
                              return;
                            }

                            if (!hasAccess(movie.id)) {
                              if (priceFrom === 0) {
                                navigate(`/watch/${movie.id}?episode=${episode.id}`);
                              } else {
                                setIsPurchaseModalOpen(true);
                              }
                              return;
                            }

                            navigate(`/watch/${movie.id}?episode=${episode.id}`);
                          }}
                        >
                          <div className="relative mb-3 aspect-video overflow-hidden rounded-xl border border-white/10">
                            <img
                              src={resizedImageUrl(episode.thumbnailUrl || episode.backdropUrl || movie.backdropUrl, { width: 480, height: 270 })}
                              alt={episode.title}
                              className="h-full w-full object-cover opacity-70 transition-opacity group-hover:opacity-100"
                              loading="lazy"
                              decoding="async"
                            />
                            <div className="absolute inset-0 flex items-center justify-center">
                              <div className="flex h-12 w-12 items-center justify-center rounded-full bg-black/50 backdrop-blur-sm transition-colors group-hover:bg-accent">
                                <PlayIcon className="ml-1 h-5 w-5 fill-current text-white" />
                              </div>
                            </div>
                            <div className="absolute bottom-2 right-2 rounded bg-black/80 px-2 py-1 text-xs font-medium text-white">
                              {formatRuntimeMinutes(episode.runtimeMinutes ?? 45, currentLanguage.code)}
                            </div>
                          </div>
                          <h4 className="font-bold text-white">{episode.title}</h4>
                          <p className="text-sm text-gray-400">{t("movie.episode", { number: episode.episodeNumber || index + 1 })}</p>
                        </div>
                      ))}
                    </div>
                  </motion.div>
                ) : null}

                {activeTab === "gallery" ? (
                  <motion.div initial={{ opacity: 0 }} animate={{ opacity: 1 }} className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    {galleryImages.map((image, index) => (
                      <button
                        key={`${image}-${index}`}
                        type="button"
                        onClick={() => setActiveGalleryIndex(index)}
                        className="group relative aspect-video overflow-hidden rounded-xl border border-white/10 bg-black text-left"
                      >
                        <img
                          src={resizedImageUrl(image, { width: 640, height: 360 })}
                          alt={`${movie.title} - ${t("movie.gallery")} ${index + 1}`}
                          className="h-full w-full object-cover opacity-80 transition duration-300 group-hover:scale-105 group-hover:opacity-100"
                          loading="lazy"
                          decoding="async"
                        />
                        <div className="absolute inset-0 bg-gradient-to-t from-black/45 to-transparent opacity-0 transition group-hover:opacity-100" />
                      </button>
                    ))}
                  </motion.div>
                ) : null}

                {activeTab === "cast" ? (
                  <motion.div initial={{ opacity: 0 }} animate={{ opacity: 1 }} className="grid grid-cols-2 gap-6 md:grid-cols-4">
                    <div className="col-span-full">
                      <h3 className="mb-4 text-sm uppercase tracking-[0.2em] text-gray-500">{t("movie.cast")}</h3>
                    </div>
                    {movie.cast.map((actor) => (
                      <div key={actor.id} className="flex items-center space-x-4">
                        <img src={resizedImageUrl(actor.avatarUrl, { width: 96, height: 96 })} alt={actor.name} className="h-16 w-16 rounded-full object-cover" loading="lazy" decoding="async" />
                        <div>
                          <p className="font-medium text-white">{actor.name}</p>
                          <p className="text-sm text-gray-400">{actor.role}</p>
                        </div>
                      </div>
                    ))}
                    {(movie.crew || []).length > 0 ? (
                      <>
                        <div className="col-span-full pt-4">
                          <h3 className="mb-4 text-sm uppercase tracking-[0.2em] text-gray-500">{t("movie.crew")}</h3>
                        </div>
                        {(movie.crew || []).map((member) => (
                          <div key={member.id} className="flex items-center space-x-4">
                            <img src={resizedImageUrl(member.avatarUrl, { width: 96, height: 96 })} alt={member.name} className="h-16 w-16 rounded-full object-cover" loading="lazy" decoding="async" />
                            <div>
                              <p className="font-medium text-white">{member.name}</p>
                              <p className="text-sm text-gray-400">{member.job}</p>
                            </div>
                          </div>
                        ))}
                      </>
                    ) : null}
                  </motion.div>
                ) : null}

                {activeTab === "trailers" ? (
                  <motion.div initial={{ opacity: 0 }} animate={{ opacity: 1 }} className="grid max-w-5xl gap-4 md:grid-cols-2">
                    {videos.map((video) => (
                      <div
                        key={video.id}
                        className="group relative aspect-video cursor-pointer overflow-hidden rounded-xl border border-white/10 bg-black"
                        onClick={() => openTrailer(video.id)}
                      >
                        <img
                          src={resizedImageUrl(video.thumbnailUrl || movie.backdropUrl, { width: 640, height: 360 })}
                          alt={video.title}
                          className="h-full w-full object-cover opacity-60"
                          loading="lazy"
                          decoding="async"
                        />
                        <div className="absolute inset-0 flex items-center justify-center">
                          <button className="flex h-16 w-16 items-center justify-center rounded-full bg-accent/90 backdrop-blur-md transition-transform group-hover:scale-110 hover:bg-accent">
                            <PlayIcon className="ml-1 h-8 w-8 fill-current text-white" />
                          </button>
                        </div>
                        <div className="absolute bottom-4 left-4">
                          <h3 className="text-lg font-bold text-white">{video.title}</h3>
                        </div>
                      </div>
                    ))}
                  </motion.div>
                ) : null}

                {activeTab === "reviews" ? (
                  <motion.div initial={{ opacity: 0 }} animate={{ opacity: 1 }} className="max-w-3xl space-y-6">
                    <div className="glass-panel rounded-xl p-6">
                      <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                          <h3 className="text-xl font-bold text-white">{t("movie.reviews")}</h3>
                          <p className="text-sm text-gray-400">
                            {reviewsSummary.count > 0
                              ? t("movie.reviews_summary", { count: reviewsSummary.count, average: reviewsSummary.averageRating.toFixed(1) })
                              : t("movie.first_review")}
                          </p>
                        </div>
                        <StarRating rating={reviewsSummary.averageRating || 0} size="sm" />
                      </div>

                      <div className="space-y-4 rounded-xl border border-white/10 bg-black/20 p-4">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                          <div>
                            <p className="font-medium text-white">
                              {isAuthenticated ? t("movie.your_review") : t("movie.login_to_review")}
                            </p>
                            <p className="text-xs text-gray-500">{t("movie.review_hint")}</p>
                          </div>
                          <StarRating rating={reviewRating} interactive onRate={setReviewRating} size="md" />
                        </div>
                        <textarea
                          ref={reviewTextareaRef}
                          value={reviewComment}
                          onChange={(event) => setReviewComment(event.target.value)}
                          disabled={!isAuthenticated || isReviewSubmitting}
                          placeholder={t("movie.review_placeholder")}
                          className="min-h-28 w-full rounded-lg border border-white/10 bg-surface px-4 py-3 text-sm text-white outline-none transition focus:border-accent disabled:cursor-not-allowed disabled:opacity-60"
                        />
                        {reviewError ? <p className="text-sm text-red-400">{reviewError}</p> : null}
                        {moderationNotice ? <p className="text-sm text-emerald-300">{moderationNotice}</p> : null}
                        <div className="flex justify-end">
                          <button
                            onClick={() => void handleSubmitReview()}
                            disabled={isReviewSubmitting || isAuthLoading}
                            className="rounded-lg bg-accent px-5 py-2 text-sm font-bold text-white transition hover:bg-red-700 disabled:opacity-60"
                          >
                            {!isAuthenticated
                              ? t("movie.review_login_button")
                              : isReviewSubmitting
                                ? t("movie.review_saving")
                                : ownReview
                                  ? t("movie.review_update")
                                  : t("movie.review_save")}
                          </button>
                        </div>
                      </div>
                    </div>

                    {isReviewsLoading ? (
                      <div className="glass-panel rounded-xl p-6 text-center text-sm text-gray-400">{t("movie.reviews_loading")}</div>
                    ) : reviews.length === 0 ? (
                      <div className="glass-panel rounded-xl p-6 text-center text-sm text-gray-400">{t("movie.reviews_empty")}</div>
                    ) : (
                      reviews.map((review) => (
                        <ReviewCard
                          key={review.id}
                          review={review}
                          onEdit={isAuthenticated && String(review.userId) === String(userId) ? () => handleEditReview(review) : undefined}
                          onDelete={isAuthenticated && String(review.userId) === String(userId) ? () => void handleDeleteReview(review) : undefined}
                          isDeleting={deletingReviewId === review.id}
                          editLabel={t("movie.review_edit")}
                          deleteLabel={t("movie.review_delete")}
                          onReport={String(review.userId) !== String(userId) ? (reason) => void handleReportReview(review, reason) : undefined}
                          onBlock={String(review.userId) !== String(userId) ? () => void handleBlockAuthor(review) : undefined}
                          moderationLabels={{
                            menu: t("movie.review_options"),
                            report: t("movie.review_report"),
                            block: t("movie.review_block"),
                            reasons: {
                              offensive: t("movie.review_reason_offensive"),
                              spam: t("movie.review_reason_spam"),
                              spoiler: t("movie.review_reason_spoiler"),
                              other: t("movie.review_reason_other"),
                            },
                          }}
                        />
                      ))
                    )}
                  </motion.div>
                ) : null}
              </div>
            </div>
          </motion.div>
        </div>
      </div>

      <div className="mt-12">
        <Carousel title={t("movie.related")} movies={relatedMovies.slice(0, 12)} />
      </div>

      <PurchaseModal
        isOpen={isPurchaseModalOpen}
        onClose={() => setIsPurchaseModalOpen(false)}
        movie={movie}

      />

      <AnimatePresence>
        {activeGalleryImage ? (
          <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/90 p-4 backdrop-blur-sm">
            <motion.button
              type="button"
              aria-label={t("common.close")}
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              className="absolute inset-0 cursor-default"
              onClick={() => setActiveGalleryIndex(null)}
            />
            <motion.div
              initial={{ opacity: 0, scale: 0.96 }}
              animate={{ opacity: 1, scale: 1 }}
              exit={{ opacity: 0, scale: 0.96 }}
              className="relative z-10 max-h-[90vh] w-full max-w-6xl overflow-hidden rounded-2xl border border-white/10 bg-black shadow-2xl"
            >
              <button
                type="button"
                onClick={() => setActiveGalleryIndex(null)}
                className="absolute right-4 top-4 z-20 rounded-full bg-black/60 p-2 text-white transition hover:bg-black/80"
                aria-label={t("common.close")}
              >
                <XIcon className="h-6 w-6" />
              </button>
              <img
                src={resizedImageUrl(activeGalleryImage, { width: 1280 })}
                alt={`${movie.title} - ${t("movie.gallery")}`}
                className="max-h-[90vh] w-full object-contain"
              />
            </motion.div>
          </div>
        ) : null}

        {showTrailerModal ? (
          <div className="fixed inset-0 z-50 flex items-center justify-center p-4 md:p-12">
            <motion.div
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              className="absolute inset-0 bg-black/95 backdrop-blur-md"
              onClick={() => setShowTrailerModal(false)}
            />

            <motion.div
              initial={{ scale: 0.95, opacity: 0 }}
              animate={{ scale: 1, opacity: 1 }}
              exit={{ scale: 0.95, opacity: 0 }}
              className="relative z-10 aspect-video w-full max-w-6xl overflow-hidden rounded-2xl border border-white/10 bg-black shadow-2xl"
            >
              <button
                onClick={() => setShowTrailerModal(false)}
                className="absolute top-4 right-4 z-20 rounded-full bg-black/50 p-2 text-white backdrop-blur-md transition-colors hover:bg-accent"
              >
                <XIcon className="h-6 w-6" />
              </button>

              <UniversalVideoPlayer
                sourceUrl={activeVideo?.videoUrl}
                posterUrl={resizedImageUrl(activeVideo?.thumbnailUrl || movie.backdropUrl, { width: 1280, height: 720 })}
                title={activeVideo?.title || movie.title}
              />
            </motion.div>
          </div>
        ) : null}
      </AnimatePresence>
    </div>
  );
}
