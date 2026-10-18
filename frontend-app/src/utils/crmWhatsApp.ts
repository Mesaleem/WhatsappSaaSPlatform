import type { User } from '../types/auth';

/**
 * Whether the CRM can send on WhatsApp for this user's account: its plan has a WhatsApp
 * engine (QR or Meta). Mirrors the backend's CrmDeliveryService::canUseWhatsApp() -- the CRM
 * plan sends quotations, invoices and receipts on WhatsApp without the general sending tools
 * (no whatsapp_send capability), so the capability is not the test (2026-10-17).
 * A Super Admin acting for a client is not held back here; the backend decides.
 */
export function crmCanUseWhatsApp(user: User | null | undefined, isSuperAdmin: boolean): boolean {
  if (isSuperAdmin) return true;
  const engine = user?.account?.current_subscription?.engine_type;
  return engine === 'qr' || engine === 'meta';
}
