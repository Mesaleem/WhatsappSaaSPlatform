import { useCallback, useEffect, useRef, useState } from 'react';
import { Bell } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import notificationService from '../../services/notificationService';
import { useAuth } from '../../core/context/AuthContext';
import type { InAppNotification } from '../../types/notifications';
import { indigo } from '../../theme/signalIndigo';

const POLL_INTERVAL_MS = 60_000;
/** Where a client sees its own template requests (TemplateService::CLIENT_TEMPLATES_LINK). */
const CLIENT_TEMPLATES_LINK = '/alerts/send?templates=mine';

function timeAgo(iso: string): string {
  const seconds = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 1000));
  if (seconds < 60) return 'just now';
  const minutes = Math.floor(seconds / 60);
  if (minutes < 60) return `${minutes}m ago`;
  const hours = Math.floor(minutes / 60);
  if (hours < 24) return `${hours}h ago`;
  return `${Math.floor(hours / 24)}d ago`;
}

/**
 * Header notification bell — Advanced Broadcast Engine's in-app
 * notification inbox. Deliberately POLLING-ONLY (no websocket/SSE): this
 * environment has no verified real-time transport (Module 4's Baileys
 * qr-engine-service is the only other "live" piece of this platform, and
 * it's a separate Node service, not something this React app can assume
 * a socket to), and adding one now would be new, unverifiable
 * infrastructure. A 60s poll for the unread count is a disclosed,
 * deliberately modest tradeoff — good enough for "you have a new
 * announcement", not meant to feel like chat.
 */
export default function NotificationBell() {
  const [unreadCount, setUnreadCount] = useState(0);
  const [isOpen, setIsOpen] = useState(false);
  const [items, setItems] = useState<InAppNotification[]>([]);
  const [isLoadingItems, setIsLoadingItems] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);

  const refreshCount = useCallback(() => {
    notificationService
      .unreadCount()
      .then(setUnreadCount)
      .catch(() => undefined);
  }, []);

  useEffect(() => {
    refreshCount();
    const timer = setInterval(refreshCount, POLL_INTERVAL_MS);
    return () => clearInterval(timer);
  }, [refreshCount]);

  useEffect(() => {
    const onClickOutside = (e: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
        setIsOpen(false);
      }
    };
    document.addEventListener('mousedown', onClickOutside);
    return () => document.removeEventListener('mousedown', onClickOutside);
  }, []);

  const openPanel = () => {
    setIsOpen((v) => !v);
    if (!isOpen) {
      setIsLoadingItems(true);
      notificationService
        .listInbox(1, 8)
        .then((res) => setItems(res.data))
        .catch(() => setItems([]))
        .finally(() => setIsLoadingItems(false));
    }
  };

  const navigate = useNavigate();
  const { isSuperAdmin, hasPermission, hasModule } = useAuth();

  // Whether this user can open a notification's page — the same guards App.tsx puts on these
  // routes, so a click never lands on /unauthorized.
  const canOpen = (link: string) => {
    if (isSuperAdmin()) return true;
    const path = link.split('?')[0];
    if (path.startsWith('/admin/templates')) return hasPermission('manage-templates');
    if (path === '/alerts/send') return hasPermission('send-messages') && hasModule('send_alert');
    if (path === '/billing') return hasPermission('manage-subscriptions') && hasModule('billing');
    if (path === '/add-ons') return hasModule('billing');
    if (path === '/settings/whatsapp') return hasModule('whatsapp_setup');
    return true;
  };

  // Older "template rejected" notifications point a client at Template Manager; it goes to its own
  // templates instead, and to the dashboard when it cannot open that page either.
  const resolveLink = (link: string) => {
    if (canOpen(link)) return link;
    if (link.startsWith('/admin/templates') && canOpen(CLIENT_TEMPLATES_LINK)) return CLIENT_TEMPLATES_LINK;
    return '/';
  };

  // Opens the page a notification is about, after marking it read. Only in-app paths are followed.
  const openNotification = (n: InAppNotification) => {
    void handleMarkRead(n.id);
    if (n.link && n.link.startsWith('/') && !n.link.startsWith('//')) {
      setIsOpen(false);
      navigate(resolveLink(n.link));
    }
  };

  const handleMarkRead = async (id: number) => {
    setItems((prev) => prev.map((n) => (n.id === id ? { ...n, is_read: true } : n)));
    try {
      await notificationService.markRead(id);
      refreshCount();
    } catch {
      // Best-effort UI state; a failed mark-read just leaves the badge stale until the next poll.
    }
  };

  const handleMarkAllRead = async () => {
    setItems((prev) => prev.map((n) => ({ ...n, is_read: true })));
    setUnreadCount(0);
    try {
      await notificationService.markAllRead();
    } catch {
      refreshCount();
    }
  };

  return (
    <div ref={containerRef} className="sm:relative">
      <button
        onClick={openPanel}
        aria-label="Notifications"
        aria-expanded={isOpen}
        className="relative flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-slate-500 transition hover:bg-slate-100 sm:h-9 sm:w-9"
      >
        <Bell className="h-5 w-5" />
        {unreadCount > 0 && (
          <span className="absolute right-0 top-0.5 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold leading-none text-white ring-1 ring-white">
            {unreadCount > 9 ? '9+' : unreadCount}
          </span>
        )}
      </button>

      {isOpen && (
        <div
          className="absolute right-2 top-full z-50 w-80 max-w-[calc(100vw-1rem)] overflow-hidden rounded-xl bg-white shadow-xl sm:right-0 sm:mt-2"
          style={{ border: `1px solid ${indigo.border}` }}
        >
          <div className="flex items-center justify-between border-b px-3 py-2.5" style={{ borderColor: indigo.border }}>
            <span className="text-sm font-semibold" style={{ color: indigo.ink }}>
              Notifications
            </span>
            {items.some((n) => !n.is_read) && (
              <button onClick={() => void handleMarkAllRead()} className="text-xs font-medium text-emerald-700 hover:text-emerald-800">
                Mark all read
              </button>
            )}
          </div>
          <div className="max-h-[min(24rem,calc(100dvh-11rem))] overflow-y-auto">
            {isLoadingItems ? (
              <div className="px-4 py-6 text-center text-sm text-slate-400">Loading…</div>
            ) : items.length === 0 ? (
              <div className="px-4 py-6 text-center text-sm text-slate-400">You're all caught up.</div>
            ) : (
              items.map((n) => (
                <button
                  key={n.id}
                  onClick={() => openNotification(n)}
                  className={`block w-full border-b px-3 py-2.5 text-left text-sm last:border-b-0 hover:bg-slate-50 ${
                    n.is_read ? '' : 'bg-emerald-50/50'
                  }`}
                  style={{ borderColor: indigo.border }}
                >
                  <div className="flex items-start gap-2">
                    {!n.is_read && <span className="mt-1.5 h-1.5 w-1.5 flex-shrink-0 rounded-full bg-emerald-600" />}
                    <div className="min-w-0 flex-1">
                      <div className="truncate font-medium text-slate-900">{n.title}</div>
                      <div className="mt-0.5 text-xs text-slate-400">{timeAgo(n.created_at)}</div>
                    </div>
                  </div>
                </button>
              ))
            )}
          </div>
        </div>
      )}
    </div>
  );
}
