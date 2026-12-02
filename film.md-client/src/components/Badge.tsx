import React from 'react';
import type { MovieBadge } from '../types';
interface BadgeProps {
  variant: 'new' | 'trending' | 'hd' | 'price';
  text: string;
  className?: string;
}
export function Badge({ variant, text, className = '' }: BadgeProps) {
  const baseClasses =
  'px-2 py-0.5 text-xs font-bold rounded uppercase tracking-wider';
  const variants = {
    new: 'bg-accentGreen text-background',
    trending: 'bg-gradient-to-r from-accent to-orange-500 text-white',
    hd: 'bg-accentCyan text-background',
    price: 'bg-surfaceHover text-accentGreen border border-accentGreen/30'
  };
  return (
    <span className={`${baseClasses} ${variants[variant]} ${className}`}>
      {text}
    </span>);

}

/** A badge from the admin taxonomy, tinted with the colour set on it there. */
export function TaxonomyBadge({ badge, className = '' }: { badge: MovieBadge; className?: string }) {
  const color = badge.color && /^#[0-9a-f]{3,8}$/i.test(badge.color) ? badge.color : null;

  return (
    <span
      className={`px-2 py-0.5 text-xs font-bold rounded uppercase tracking-wider text-white shadow-sm ${color ? '' : 'bg-accent'} ${className}`}
      style={color ? { backgroundColor: color, boxShadow: '0 0 0 1px rgba(255,255,255,0.18)' } : undefined}
    >
      {badge.label}
    </span>
  );
}
