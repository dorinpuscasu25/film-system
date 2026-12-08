import { useEffect, useRef, useState } from 'react';
import { Review } from '../types';
import { BanIcon, FlagIcon, MoreHorizontalIcon, PencilIcon, Trash2Icon } from 'lucide-react';
import { StarRating } from './StarRating';
import type { ReviewReportReason } from '../lib/session';

export interface ReviewModerationLabels {
  menu: string;
  report: string;
  block: string;
  reasons: Record<ReviewReportReason, string>;
}

const REPORT_REASONS: ReviewReportReason[] = ['offensive', 'spam', 'spoiler', 'other'];

interface ReviewCardProps {
  review: Review;
  onDelete?: () => void;
  onEdit?: () => void;
  isDeleting?: boolean;
  deleteLabel?: string;
  editLabel?: string;
  /** Someone else's review: report it to moderation, or block its author. */
  onReport?: (reason: ReviewReportReason) => void;
  onBlock?: () => void;
  moderationLabels?: ReviewModerationLabels;
}

export function ReviewCard({
  review,
  onDelete,
  onEdit,
  isDeleting = false,
  deleteLabel = 'Delete review',
  editLabel = 'Edit review',
  onReport,
  onBlock,
  moderationLabels,
}: ReviewCardProps) {
  const [isMenuOpen, setIsMenuOpen] = useState(false);
  const menuRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    if (!isMenuOpen) {
      return;
    }
    const close = (event: MouseEvent) => {
      if (menuRef.current && !menuRef.current.contains(event.target as Node)) {
        setIsMenuOpen(false);
      }
    };
    document.addEventListener('mousedown', close);
    return () => document.removeEventListener('mousedown', close);
  }, [isMenuOpen]);

  return (
    <div className="glass-panel flex flex-col space-y-4 rounded-xl p-6">
      <div className="flex items-center justify-between">
        <div className="flex items-center space-x-3">
          <div className="flex h-10 w-10 items-center justify-center rounded-full bg-gradient-to-br from-surfaceHover to-gray-600 font-bold text-white">
            {review.userAvatar}
          </div>
          <div>
            <h4 className="font-medium text-white">{review.userName}</h4>
            <p className="text-xs text-gray-400">
              {new Date(review.date).toLocaleDateString()}
            </p>
          </div>
        </div>
        <div className="flex items-center gap-3">
          <StarRating rating={review.rating} size="sm" />
          {onEdit ? (
            <button
              type="button"
              onClick={onEdit}
              aria-label={editLabel}
              title={editLabel}
              className="rounded-full p-2 text-gray-300 transition hover:bg-white/10 hover:text-white"
            >
              <PencilIcon className="h-4 w-4" />
            </button>
          ) : null}
          {onDelete ? (
            <button
              type="button"
              onClick={onDelete}
              disabled={isDeleting}
              aria-label={deleteLabel}
              title={deleteLabel}
              className="rounded-full p-2 text-red-400 transition hover:bg-red-500/15 hover:text-red-300 disabled:opacity-50"
            >
              <Trash2Icon className="h-4 w-4" />
            </button>
          ) : null}
          {(onReport || onBlock) && moderationLabels ? (
            <div className="relative" ref={menuRef}>
              <button
                type="button"
                onClick={() => setIsMenuOpen((value) => !value)}
                aria-label={moderationLabels.menu}
                title={moderationLabels.menu}
                aria-haspopup="menu"
                aria-expanded={isMenuOpen}
                className="rounded-full p-2 text-gray-300 transition hover:bg-white/10 hover:text-white"
              >
                <MoreHorizontalIcon className="h-4 w-4" />
              </button>
              {isMenuOpen ? (
                <div role="menu" className="absolute right-0 top-10 z-20 w-64 overflow-hidden rounded-xl border border-white/10 bg-zinc-950 py-1 shadow-2xl">
                  {onReport ? (
                    <>
                      <p className="flex items-center gap-2 px-4 pb-1 pt-2 text-xs font-semibold uppercase tracking-wider text-gray-500">
                        <FlagIcon className="h-3 w-3" />
                        {moderationLabels.report}
                      </p>
                      {REPORT_REASONS.map((reason) => (
                        <button
                          key={reason}
                          type="button"
                          role="menuitem"
                          onClick={() => {
                            setIsMenuOpen(false);
                            onReport(reason);
                          }}
                          className="block w-full px-4 py-2 text-left text-sm text-gray-200 hover:bg-white/10"
                        >
                          {moderationLabels.reasons[reason]}
                        </button>
                      ))}
                    </>
                  ) : null}
                  {onBlock ? (
                    <button
                      type="button"
                      role="menuitem"
                      onClick={() => {
                        setIsMenuOpen(false);
                        onBlock();
                      }}
                      className="flex w-full items-center gap-2 border-t border-white/10 px-4 py-2 text-left text-sm text-red-300 hover:bg-red-500/10"
                    >
                      <BanIcon className="h-4 w-4" />
                      {moderationLabels.block}
                    </button>
                  ) : null}
                </div>
              ) : null}
            </div>
          ) : null}
        </div>
      </div>

      <p className="text-sm leading-relaxed text-gray-300">{review.comment}</p>
    </div>
  );
}
