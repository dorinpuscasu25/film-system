import React, { useMemo, useState } from 'react';
import { motion } from 'framer-motion';
import { PlayIcon, HeartIcon } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { Movie } from '../types';
import { Badge, TaxonomyBadge } from './Badge';
import { StarRating } from './StarRating';
import { useWallet } from '../contexts/WalletContext';
import { useLanguage } from '../contexts/LanguageContext';
import { imageSrcSet, resizedImageUrl } from '../lib/images';
interface MovieCardProps {
  movie: Movie;
  fluid?: boolean;
}

function supportsInlineTrailerPreview(url?: string) {
  if (!url) {
    return false;
  }

  return /\.(mp4|webm|ogg)(\?.*)?$/i.test(url);
}

export function MovieCard({ movie, fluid = false }: MovieCardProps) {
  const navigate = useNavigate();
  const { isFavorite, toggleFavorite } = useWallet();
  const { t } = useLanguage();
  const [isPreviewActive, setIsPreviewActive] = useState(false);
  const fav = isFavorite(movie.id);
  const previewUrl = useMemo(
    () => (supportsInlineTrailerPreview(movie.trailerUrl) ? movie.trailerUrl : ""),
    [movie.trailerUrl],
  );
  const lowestPrice =
  movie.offers && movie.offers.length > 0 ?
  Math.min(...movie.offers.map((offer) => offer.price)) :
  movie.price;
  return (
    <motion.div
      className={`relative group cursor-pointer rounded-lg overflow-hidden aspect-[2/3] bg-surface ${
        fluid
          ? "min-w-0 w-full"
          : "flex-shrink-0 w-40 sm:w-44 md:w-52 lg:w-56 2xl:w-64 min-[2200px]:w-72 min-[3000px]:w-80"
      }`}
      whileHover={{
        scale: 1.05,
        zIndex: 10
      }}
      transition={{
        duration: 0.2
      }}
      onMouseEnter={() => setIsPreviewActive(true)}
      onMouseLeave={() => setIsPreviewActive(false)}
      onClick={() => navigate(`/movie/${movie.id}`)}>
      
      <img
        src={resizedImageUrl(movie.posterUrl, { width: 320, height: 480 })}
        srcSet={imageSrcSet(movie.posterUrl, [
          { width: 240, height: 360, descriptor: '240w' },
          { width: 320, height: 480, descriptor: '320w' },
          { width: 480, height: 720, descriptor: '480w' },
        ])}
        sizes={
          fluid
            ? "(min-width: 1280px) 20vw, (min-width: 1024px) 25vw, (min-width: 768px) 33vw, calc((100vw - 48px) / 2)"
            : "(min-width: 3000px) 320px, (min-width: 2200px) 288px, (min-width: 1536px) 256px, (min-width: 1024px) 224px, (min-width: 768px) 208px, (min-width: 640px) 176px, 160px"
        }
        alt={movie.title}
        className="w-full h-full object-cover"
        loading="lazy"
        decoding="async" />

      {previewUrl && isPreviewActive ? (
        <video
          className="absolute inset-0 hidden h-full w-full object-cover md:block"
          src={previewUrl}
          muted
          playsInline
          autoPlay
          loop
          preload="metadata"
        />
      ) : null}
      

      {/* Badges: only the ones set on the title in the admin taxonomy. */}
      {movie.badges && movie.badges.length > 0 ? (
        <div className="absolute top-2 left-2 flex flex-col items-start space-y-1">
          {movie.badges.map((badge) => (
            <TaxonomyBadge key={badge.slug} badge={badge} />
          ))}
        </div>
      ) : null}

      {/* Price + Favorite */}
      <div className="absolute top-2 right-2 flex flex-col items-end space-y-1">
        <Badge
          variant="price"
          text={lowestPrice === 0 ? t("common.free") : `${lowestPrice} MDL`} />
        
        <button
          onClick={(e) => {
            e.stopPropagation();
            void toggleFavorite(movie.id);
          }}
          className="w-7 h-7 rounded-full bg-black/50 backdrop-blur-sm flex items-center justify-center transition-colors hover:bg-black/70">
          
          <HeartIcon
            className={`w-4 h-4 ${fav ? 'text-accent fill-current' : 'text-white/70'}`} />
          
        </button>
      </div>

      {/* Hover Overlay */}
      <div className="absolute inset-0 bg-gradient-to-t from-background via-background/80 to-transparent opacity-0 group-hover:opacity-100 transition-opacity duration-300 flex flex-col justify-end p-4">
        <div className="transform translate-y-4 group-hover:translate-y-0 transition-transform duration-300">
          <h3 className="text-white font-bold text-sm md:text-base line-clamp-1 mb-1">
            {movie.title}
          </h3>
          {movie.tagline ? (
            <p className="mb-2 line-clamp-2 text-xs font-medium leading-snug text-white/85">
              {movie.tagline}
            </p>
          ) : null}
          <div className="flex items-center space-x-2 text-xs text-gray-300 mb-2">
            <span>{movie.year}</span>
            {movie.genres[0] ? (
              <>
                <span>•</span>
                <span className="line-clamp-1">{movie.genres[0]}</span>
              </>
            ) : null}
          </div>
          {movie.rating > 0 ? (
            <div className="mb-3">
              <StarRating rating={movie.rating} size="sm" />
            </div>
          ) : null}
          <button className="w-full bg-accent hover:bg-red-700 text-white py-1.5 rounded flex items-center justify-center space-x-1 transition-colors">
            <PlayIcon className="w-4 h-4 fill-current" />
            <span className="text-xs font-semibold uppercase tracking-wider">
              {t("common.details")}
            </span>
          </button>
        </div>
      </div>
    </motion.div>);

}
