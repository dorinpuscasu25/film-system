import { useEffect, useState } from 'react';
import { BanIcon, Loader2Icon } from 'lucide-react';
import { useLanguage } from '../contexts/LanguageContext';
import { BlockedUserPayload, fetchBlockedUsers, unblockStorefrontUser } from '../lib/session';

/**
 * People whose reviews the viewer blocked (on the web or in the app), with the way back:
 * unblocking shows their reviews again everywhere.
 */
export function BlockedUsersCard() {
  const { t } = useLanguage();
  const [items, setItems] = useState<BlockedUserPayload[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [busyId, setBusyId] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    fetchBlockedUsers()
      .then((response) => {
        if (active) setItems(response.items);
      })
      .catch(() => {
        if (active) setItems([]);
      })
      .finally(() => {
        if (active) setIsLoading(false);
      });
    return () => {
      active = false;
    };
  }, []);

  const unblock = async (item: BlockedUserPayload) => {
    setBusyId(item.id);
    setError(null);
    try {
      await unblockStorefrontUser(item.id);
      setItems((current) => current.filter((value) => value.id !== item.id));
    } catch (unblockError) {
      setError(unblockError instanceof Error ? unblockError.message : t('dashboard.unblock_failed'));
    } finally {
      setBusyId(null);
    }
  };

  return (
    <div className="space-y-4 rounded-2xl border border-white/10 bg-white/5 p-8 lg:col-span-2">
      <h3 className="flex items-center gap-2 border-b border-white/10 pb-4 text-xl font-bold text-white">
        <BanIcon className="h-5 w-5 text-gray-400" />
        {t('dashboard.blocked_users')}
      </h3>
      <p className="text-sm text-gray-400">{t('dashboard.blocked_users_hint')}</p>
      {isLoading ? (
        <Loader2Icon className="h-5 w-5 animate-spin text-gray-400" />
      ) : items.length === 0 ? (
        <p className="text-sm text-gray-500">{t('dashboard.blocked_users_empty')}</p>
      ) : (
        <ul className="divide-y divide-white/10 rounded-xl border border-white/10 bg-black/20">
          {items.map((item) => (
            <li key={item.id} className="flex items-center justify-between gap-4 px-4 py-3">
              <span className="text-white">{item.name}</span>
              <button
                type="button"
                disabled={busyId === item.id}
                onClick={() => void unblock(item)}
                className="rounded-lg border border-white/15 px-4 py-1.5 text-sm font-medium text-white transition hover:bg-white/10 disabled:opacity-50"
              >
                {t('dashboard.unblock')}
              </button>
            </li>
          ))}
        </ul>
      )}
      {error ? <p className="text-sm text-red-400">{error}</p> : null}
    </div>
  );
}
