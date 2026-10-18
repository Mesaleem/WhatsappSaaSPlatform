import axiosInstance from '../core/api/axiosInstance';
import type {
  AdminSupportTicket,
  RaiseTicketPayload,
  SupportCounts,
  SupportStatus,
  SupportTicket,
  SupportTicketListItem,
} from '../types/support';

/** Customer support (2026-10-18): website complaints, a user's Help & Support, the Super Admin queue. */
const supportService = {
  // ---- website (no login)
  raisePublic(payload: RaiseTicketPayload) {
    return axiosInstance
      .post<{ message: string; data: { code: string; status: SupportStatus } }>('/public/support-tickets', payload)
      .then((res) => res.data);
  },
  track(code: string, email: string) {
    return axiosInstance.post<{ data: SupportTicket }>('/public/support-tickets/track', { code, email }).then((res) => res.data.data);
  },
  replyPublic(code: string, email: string, body: string) {
    return axiosInstance.post<{ data: SupportTicket }>('/public/support-tickets/reply', { code, email, body }).then((res) => res.data.data);
  },

  // ---- signed-in user
  mine() {
    return axiosInstance.get<{ data: SupportTicketListItem[] }>('/support/tickets').then((res) => res.data.data);
  },
  raise(payload: RaiseTicketPayload) {
    return axiosInstance.post<{ message: string; data: SupportTicket }>('/support/tickets', payload).then((res) => res.data);
  },
  show(code: string) {
    return axiosInstance.get<{ data: SupportTicket }>(`/support/tickets/${encodeURIComponent(code)}`).then((res) => res.data.data);
  },
  reply(code: string, body: string) {
    return axiosInstance.post<{ data: SupportTicket }>(`/support/tickets/${encodeURIComponent(code)}/replies`, { body }).then((res) => res.data.data);
  },

  // ---- Super Admin
  adminList(status: SupportStatus | 'pending' | 'all', q = '', page = 1) {
    return axiosInstance
      .get<{ data: AdminSupportTicket[]; current_page: number; last_page: number; total: number; counts: SupportCounts }>('/admin/support-tickets', {
        params: { status, page, ...(q ? { q } : {}) },
      })
      .then((res) => res.data);
  },
  adminSummary() {
    return axiosInstance.get<{ counts: SupportCounts; waiting: AdminSupportTicket[] }>('/admin/support-tickets/summary').then((res) => res.data);
  },
  adminShow(id: number) {
    return axiosInstance.get<{ data: AdminSupportTicket }>(`/admin/support-tickets/${id}`).then((res) => res.data.data);
  },
  adminReply(id: number, body: string, status?: SupportStatus) {
    return axiosInstance
      .post<{ message: string; data: AdminSupportTicket }>(`/admin/support-tickets/${id}/replies`, { body, ...(status ? { status } : {}) })
      .then((res) => res.data);
  },
  adminSetStatus(id: number, status: SupportStatus) {
    return axiosInstance.patch<{ message: string; data: AdminSupportTicket }>(`/admin/support-tickets/${id}`, { status }).then((res) => res.data);
  },
};

export default supportService;
