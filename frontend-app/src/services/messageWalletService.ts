import axiosInstance from '../core/api/axiosInstance';

/** Message wallet of the Meta plans (2026-10-17): pay per message, by category. Amounts in rupees. */
export type WalletCategory = 'marketing' | 'utility' | 'authentication' | 'service';

export interface WalletEntry {
  id: number;
  type: 'recharge' | 'charge' | 'adjust';
  amount: number;
  balance_after: number;
  category: WalletCategory | null;
  note: string | null;
  created_at: string | null;
}

export interface MessageWallet {
  applies: boolean;
  balance: number;
  free_service_left: number;
  free_service_per_month: number;
  rates: Record<WalletCategory, number>;
  min_recharge: number;
  entries: WalletEntry[];
}

export interface WalletSettings {
  rates: Record<WalletCategory, number>;
  free_service_per_month: number;
}

const params = (accountId?: number) => (accountId ? { params: { account_id: accountId } } : undefined);

const messageWalletService = {
  get(accountId?: number) {
    return axiosInstance.get<MessageWallet>('/billing/message-wallet', params(accountId)).then((res) => res.data);
  },

  /** Creates a recharge invoice; it is paid like any invoice (Amounts due). */
  recharge(amount: number, accountId?: number) {
    return axiosInstance
      .post<{ message: string; invoice_id: number; invoice_number: string; amount: number }>('/billing/message-wallet/recharge', { amount }, params(accountId))
      .then((res) => res.data);
  },

  /** Super Admin only. */
  settings() {
    return axiosInstance.get<WalletSettings>('/admin/message-wallet/settings').then((res) => res.data);
  },

  /** Super Admin only. */
  saveSettings(body: WalletSettings) {
    return axiosInstance.put<{ message: string }>('/admin/message-wallet/settings', body).then((res) => res.data);
  },

  /** Super Admin only. A negative amount takes money back. */
  adjust(accountId: number, amount: number, note: string) {
    return axiosInstance.post<{ message: string; balance: number }>(`/admin/message-wallet/accounts/${accountId}/adjust`, { amount, note }).then((res) => res.data);
  },
};

export default messageWalletService;
