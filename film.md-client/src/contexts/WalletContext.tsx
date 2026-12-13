import React, { ReactNode, createContext, useContext, useEffect, useMemo, useState } from "react";
import { Purchase, WalletTransaction } from "../types";
import { useAuth } from "./AuthContext";
import { useLanguage } from "./LanguageContext";
import {
  createStorefrontWalletTopUp,
  favoriteStorefrontContent,
  fetchStorefrontAccount,
  purchaseStorefrontOffer,
  unfavoriteStorefrontContent,
  updateStorefrontBillingAddress,
} from "../lib/session";
import type { StorefrontAccessLocation, StorefrontBillingAddressPayload, StorefrontTopUpMethod, StorefrontTopUpPayload } from "../lib/session";
import { formatCompactDuration } from "../lib/time";

interface WalletContextType {
  balance: number;
  currency: string;
  transactions: WalletTransaction[];
  purchases: Purchase[];
  favorites: string[];
  paymentPhone: string | null;
  billingAddress: StorefrontBillingAddressPayload | null;
  isLoading: boolean;
  addFunds: (
    amount: number,
    options: { method?: StorefrontTopUpMethod; phone?: string; billingAddress: StorefrontBillingAddressPayload; accessLocation?: StorefrontAccessLocation | null; savedCardId?: string | null; saveCard?: boolean },
  ) => Promise<StorefrontTopUpPayload>;
  saveBillingAddress: (address: StorefrontBillingAddressPayload) => Promise<StorefrontBillingAddressPayload>;
  purchaseAccess: (offerId: string, options?: { accessLocation?: StorefrontAccessLocation | null }) => Promise<void>;
  hasAccess: (movieId: string) => boolean;
  getTimeRemaining: (movieId: string) => string | null;
  toggleFavorite: (movieId: string) => Promise<void>;
  isFavorite: (movieId: string) => boolean;
  refreshWallet: () => Promise<void>;
}

const WalletContext = createContext<WalletContextType | undefined>(undefined);

function mapTransaction(transaction: Awaited<ReturnType<typeof fetchStorefrontAccount>>["transactions"][number]): WalletTransaction {
  const contentSlug = typeof transaction.meta?.content_slug === "string" ? transaction.meta.content_slug : undefined;

  return {
    id: String(transaction.id),
    type: transaction.type as WalletTransaction["type"],
    amount: Number(transaction.amount ?? 0),
    balanceAfter: Number(transaction.balance_after ?? 0),
    currency: transaction.currency,
    description: transaction.description ?? undefined,
    status: transaction.status ?? undefined,
    date: transaction.processed_at ?? transaction.created_at ?? new Date().toISOString(),
    movieTitle: contentSlug,
    channel: typeof transaction.meta?.channel === "string" ? transaction.meta.channel : undefined,
    cardBrand: typeof transaction.meta?.card_brand === "string" ? transaction.meta.card_brand : undefined,
    cardLast4: typeof transaction.meta?.card_last4 === "string" ? transaction.meta.card_last4 : undefined,
    fundingSource: typeof transaction.meta?.funding_source === "string" ? transaction.meta.funding_source : undefined,
    paymentTopUpId: typeof transaction.meta?.payment_top_up_id === "string" ? transaction.meta.payment_top_up_id : undefined,
  };
}

function mapPurchase(item: Awaited<ReturnType<typeof fetchStorefrontAccount>>["library"][number]): Purchase {
  return {
    id: String(item.id),
    movieId: item.content_slug,
    movieTitle: item.content_title,
    purchaseDate: item.granted_at ?? new Date().toISOString(),
    expiresAt: item.expires_at ?? null,
    activationDeadlineAt: item.activation_deadline_at ?? null,
    activatedAt: item.activated_at ?? null,
    price: Number(item.price_amount ?? 0),
    currency: item.currency,
    quality: item.quality ?? undefined,
    accessType: item.access_type,
    isActive: Boolean(item.is_active),
    posterUrl: item.poster_url ?? undefined,
    backdropUrl: item.backdrop_url ?? undefined,
    contentType: item.content_type,
  };
}

export function WalletProvider({ children }: { children: ReactNode }) {
  const { isAuthenticated, user, activeProfile, isLoading: isAuthLoading } = useAuth();
  const { currentLanguage, t } = useLanguage();
  const [balance, setBalance] = useState<number>(0);
  const [currency, setCurrency] = useState<string>("MDL");
  const [transactions, setTransactions] = useState<WalletTransaction[]>([]);
  const [purchases, setPurchases] = useState<Purchase[]>([]);
  const [favoritesByProfile, setFavoritesByProfile] = useState<Record<string, string[]>>({});
  const [paymentPhone, setPaymentPhone] = useState<string | null>(null);
  const [billingAddress, setBillingAddress] = useState<StorefrontBillingAddressPayload | null>(null);
  const [isLoading, setIsLoading] = useState(false);

  const favorites = useMemo(() => {
    if (!activeProfile) {
      return [];
    }

    return favoritesByProfile[activeProfile.id] ?? [];
  }, [activeProfile, favoritesByProfile]);

  const loadAccount = async () => {
    if (!user) {
      setBalance(0);
      setCurrency("MDL");
      setTransactions([]);
      setPurchases([]);
      setFavoritesByProfile({});
      setPaymentPhone(null);
      setBillingAddress(null);
      return;
    }

    setIsLoading(true);

    try {
      const response = await fetchStorefrontAccount(currentLanguage.code);
      setBalance(Number(response.wallet.balance_amount ?? 0));
      setCurrency(response.wallet.currency ?? "MDL");
      setTransactions((response.transactions ?? []).map(mapTransaction));
      setPurchases((response.library ?? []).map(mapPurchase));
      setFavoritesByProfile(response.favorites_by_profile ?? {});
      setPaymentPhone(response.payment_phone ?? response.user.payment_phone ?? null);
      setBillingAddress(response.billing_address ?? response.user.billing_address ?? null);
    } catch {
      setBalance(0);
      setCurrency("MDL");
      setTransactions([]);
      setPurchases([]);
      setFavoritesByProfile({});
      setPaymentPhone(null);
      setBillingAddress(null);
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    if (isAuthLoading) {
      return;
    }

    if (!isAuthenticated || !user) {
      setBalance(0);
      setCurrency("MDL");
      setTransactions([]);
      setPurchases([]);
      setFavoritesByProfile({});
      setPaymentPhone(null);
      setBillingAddress(null);
      return;
    }

    void loadAccount();
  }, [currentLanguage.code, isAuthenticated, isAuthLoading, user?.id]);

  const addFunds = async (
    amount: number,
    options: { method?: StorefrontTopUpMethod; phone?: string; billingAddress: StorefrontBillingAddressPayload; accessLocation?: StorefrontAccessLocation | null; savedCardId?: string | null; saveCard?: boolean },
  ) => {
    if (activeProfile?.isKids) {
      throw new Error(t("wallet.kids_restricted"));
    }

    const response = await createStorefrontWalletTopUp({
      method: options.method ?? "card",
      amount,
      currency,
      account_profile_id: activeProfile?.id ?? null,
      phone: options?.phone,
      billing_address: options.billingAddress,
      locale: currentLanguage.code,
      access_location: options.accessLocation ?? null,
      saved_card_id: options.savedCardId ?? undefined,
      save_card: options.saveCard || undefined,
    });

    if (options.phone) {
      setPaymentPhone(options.phone);
    }

    if (response.top_up.billing_address) {
      setBillingAddress({
        ...options.billingAddress,
        id: response.top_up.billing_address_id ?? options.billingAddress.id,
        ...response.top_up.billing_address,
      });
    } else {
      setBillingAddress(options.billingAddress);
    }

    return response.top_up;
  };

  const saveBillingAddress = async (address: StorefrontBillingAddressPayload) => {
    const response = await updateStorefrontBillingAddress({ ...address, id: address.id ?? billingAddress?.id });
    setBillingAddress(response.billing_address);

    return response.billing_address;
  };

  const purchaseAccess = async (offerId: string, options?: { accessLocation?: StorefrontAccessLocation | null }) => {
    if (activeProfile?.isKids) {
      throw new Error(t("checkout.kids_restricted"));
    }

    await purchaseStorefrontOffer(offerId, currentLanguage.code, {
      accountProfileId: activeProfile?.id ?? null,
      accessLocation: options?.accessLocation ?? null,
    });
    await loadAccount();
  };

  const hasAccess = (movieId: string): boolean => {
    const purchase = purchases.find((item) => item.movieId === movieId);
    if (!purchase) {
      return false;
    }

    if (purchase.isActive === false) return false;
    if (!purchase.activatedAt && purchase.activationDeadlineAt) return new Date() < new Date(purchase.activationDeadlineAt);
    if (!purchase.expiresAt) {
      return true;
    }

    return new Date() < new Date(purchase.expiresAt);
  };

  const getTimeRemaining = (movieId: string): string | null => {
    const purchase = purchases.find((item) => item.movieId === movieId);
    if (!purchase) {
      return null;
    }

    if (!purchase.activatedAt && purchase.activationDeadlineAt) {
      return new Date() < new Date(purchase.activationDeadlineAt)
        ? t('checkout.start_before', { date: new Date(purchase.activationDeadlineAt).toLocaleDateString() }) : null;
    }
    if (!purchase.expiresAt) {
      return "Lifetime";
    }

    const now = new Date();
    const expiresAt = new Date(purchase.expiresAt);
    if (now >= expiresAt) {
      return null;
    }

    const diffMs = expiresAt.getTime() - now.getTime();
    const diffDays = Math.floor(diffMs / (1000 * 60 * 60 * 24));
    const diffHrs = Math.floor((diffMs % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
    const diffMins = Math.floor((diffMs % (1000 * 60 * 60)) / (1000 * 60));

    if (diffDays > 0) {
      return formatCompactDuration({ days: diffDays, hours: diffHrs }, currentLanguage.code);
    }

    if (diffHrs > 0) {
      return formatCompactDuration({ hours: diffHrs, minutes: diffMins }, currentLanguage.code);
    }

    return formatCompactDuration({ minutes: diffMins }, currentLanguage.code);
  };

  const toggleFavorite = async (movieId: string) => {
    if (!activeProfile) {
      return;
    }

    const response = favorites.includes(movieId)
      ? await unfavoriteStorefrontContent(activeProfile.id, movieId)
      : await favoriteStorefrontContent(activeProfile.id, movieId);

    setFavoritesByProfile(response.favorites_by_profile ?? {});
  };

  const isFavorite = (movieId: string) => favorites.includes(movieId);

  return (
    <WalletContext.Provider
      value={{
        balance,
        currency,
        transactions,
        purchases,
        favorites,
        paymentPhone,
        billingAddress,
        isLoading,
        addFunds,
        saveBillingAddress,
        purchaseAccess,
        hasAccess,
        getTimeRemaining,
        toggleFavorite,
        isFavorite,
        refreshWallet: loadAccount,
      }}
    >
      {children}
    </WalletContext.Provider>
  );
}

export function useWallet() {
  const context = useContext(WalletContext);
  if (context === undefined) {
    throw new Error("useWallet must be used within a WalletProvider");
  }
  return context;
}
