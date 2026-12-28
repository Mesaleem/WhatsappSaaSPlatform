import axiosInstance from '../core/api/axiosInstance';
import type { LeadDetail, PaginatedLeads } from '../types/leads';

const BASE = '/social/leads';

export interface ListLeadsParams {
  campaign_id?: number;
  page?: number;
  per_page?: number;
  search?: string;
}

export type FollowUpAudience = Pick<ListLeadsParams, 'campaign_id' | 'search'> &
  ({ audience: 'selected'; ids: number[] } | { audience: 'all' });
export interface FollowUpPreview { count: number; token: string; sender: string }
export interface FollowUpBatch {
  id: number; title: string; status: string; total: number; sent_count: number; failed_count: number; skipped: number; stop_reason?: string;
}

const leadsService = {
  followUps() {
    return axiosInstance.get<{ data: FollowUpBatch[] }>(BASE + '/follow-ups').then(r => r.data.data);
  },
  controlFollowUp(id: number, action: 'pause' | 'resume' | 'stop') {
    return axiosInstance.post(BASE + '/follow-ups/' + id, { action });
  },
  previewFollowUp(audience: FollowUpAudience) {
    return axiosInstance.post<FollowUpPreview>(BASE + '/follow-up', { ...audience, mode: 'preview' }).then(r => r.data);
  },
  sendFollowUp(audience: FollowUpAudience, token: string, text: string, image_path?: string) {
    return axiosInstance.post<{ batch_id: number; count: number }>(BASE + '/follow-up', {
      ...audience, mode: 'send', token, text, image_path,
    }).then(r => r.data);
  },
  retry(id: number, target: 'owner' | 'welcome') {
    return axiosInstance.post<LeadDetail>(`${BASE}/${id}/retry`, { target, confirm: true }).then(res => res.data);
  },
  list(params: ListLeadsParams = {}) {
    return axiosInstance.get<PaginatedLeads>(BASE, { params }).then((res) => res.data);
  },

  get(id: number) {
    return axiosInstance.get<LeadDetail>(`${BASE}/${id}`).then((res) => res.data);
  },
};

export default leadsService;
