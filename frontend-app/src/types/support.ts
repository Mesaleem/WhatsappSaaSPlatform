/** Customer support (2026-10-18) — see Api\SupportTicketController on the backend. */

export type SupportStatus = 'open' | 'in_progress' | 'resolved' | 'closed';

export type SupportCategory = 'whatsapp' | 'billing' | 'account' | 'technical' | 'sales' | 'other';

export const SUPPORT_CATEGORIES: { value: SupportCategory; label: string }[] = [
  { value: 'whatsapp', label: 'WhatsApp connection or sending' },
  { value: 'billing', label: 'Billing, plans or payments' },
  { value: 'account', label: 'Login or account' },
  { value: 'technical', label: 'Something is not working' },
  { value: 'sales', label: 'Plans and pricing question' },
  { value: 'other', label: 'Something else' },
];

export const STATUS_LABELS: Record<SupportStatus, string> = {
  open: 'Waiting for support',
  in_progress: 'In progress',
  resolved: 'Resolved',
  closed: 'Closed',
};

export interface SupportReply {
  id: number;
  author_type: 'customer' | 'support';
  author_name: string;
  body: string;
  created_at: string;
}

/** A complaint as its customer sees it. */
export interface SupportTicket {
  code: string;
  name: string;
  category: SupportCategory;
  category_label: string;
  subject: string;
  description: string;
  status: SupportStatus;
  created_at: string;
  updated_at: string;
  resolved_at: string | null;
  replies: SupportReply[];
}

export interface SupportTicketListItem {
  code: string;
  subject: string;
  category: SupportCategory;
  category_label: string;
  status: SupportStatus;
  replies_count: number;
  created_at: string;
  updated_at: string;
}

export interface RaiseTicketPayload {
  name?: string;
  email?: string;
  phone?: string;
  category: SupportCategory;
  subject: string;
  description: string;
  /** Honeypot (website form). */
  website?: string;
}

/** Super Admin queue row. */
export interface AdminSupportTicket {
  id: number;
  code: string;
  name: string;
  email: string;
  phone: string | null;
  account: { id: number; company_name: string } | null;
  category: SupportCategory;
  category_label: string;
  subject: string;
  status: SupportStatus;
  source: 'website_chat' | 'dashboard';
  replies_count: number;
  created_at: string;
  updated_at: string;
  description?: string;
  replies?: SupportReply[];
}

export type SupportCounts = Record<SupportStatus | 'pending', number>;
