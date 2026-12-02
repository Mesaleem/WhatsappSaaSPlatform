import axiosInstance from '../core/api/axiosInstance';

/** Lead routing (QA fixes, 2026-10-14) — backend CrmLeadSettingController. */
export interface CrmLeadSettings {
  assign_mode: 'none' | 'owner' | 'round_robin';
  notify_assignee: boolean;
  whatsapp_inbound_leads: boolean;
  /** New-lead WhatsApp alert over the QR number (2026-12-02). */
  whatsapp_alert: boolean;
  /** Blank = the account's main phone. */
  whatsapp_alert_number: string | null;
}

const crmLeadSettingsService = {
  get() {
    return axiosInstance.get<{ data: CrmLeadSettings }>('/crm/lead-settings').then((res) => res.data.data);
  },
  save(payload: CrmLeadSettings) {
    return axiosInstance.put<{ message: string; data: CrmLeadSettings }>('/crm/lead-settings', payload).then((res) => res.data);
  },
};

export default crmLeadSettingsService;
