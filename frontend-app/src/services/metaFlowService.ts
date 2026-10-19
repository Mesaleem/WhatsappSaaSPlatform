import axiosInstance from '../core/api/axiosInstance';
import type { FlowJson, MetaFlow, MetaFlowDraft, MetaFlowPayload } from '../types/metaFlow';

const BASE = '/whatsapp/meta-flows';

/** Meta WhatsApp Flows (2026-10-18) — Meta plans only. */
const metaFlowService = {
  list() {
    return axiosInstance
      .get<{ data: MetaFlow[]; categories: string[]; blank: FlowJson; meta_connected: boolean }>(BASE)
      .then((res) => res.data);
  },
  show(id: number) {
    return axiosInstance.get<{ data: MetaFlow }>(`${BASE}/${id}`).then((res) => res.data.data);
  },
  create(payload: MetaFlowPayload) {
    return axiosInstance.post<{ message: string; data: MetaFlow }>(BASE, payload).then((res) => res.data);
  },
  update(id: number, payload: MetaFlowPayload) {
    return axiosInstance.put<{ message: string; data: MetaFlow }>(`${BASE}/${id}`, payload).then((res) => res.data);
  },
  remove(id: number) {
    return axiosInstance.delete<{ message: string }>(`${BASE}/${id}`).then((res) => res.data);
  },
  sync(id: number) {
    return axiosInstance.post<{ message: string; data: MetaFlow }>(`${BASE}/${id}/sync`).then((res) => res.data);
  },
  publish(id: number) {
    return axiosInstance.post<{ message: string; data: MetaFlow }>(`${BASE}/${id}/publish`).then((res) => res.data);
  },
  preview(id: number) {
    return axiosInstance.get<{ data: { url: string | null; expires_at: string | null } }>(`${BASE}/${id}/preview`).then((res) => res.data.data);
  },
  clone(id: number) {
    return axiosInstance.post<{ message: string; data: MetaFlow }>(`${BASE}/${id}/clone`).then((res) => res.data);
  },
  generate(description: string, category?: string, currentJson?: FlowJson) {
    return axiosInstance
      .post<{ data: MetaFlowDraft }>(`${BASE}/ai-generate`, { description, ...(category ? { category } : {}), ...(currentJson ? { current_json: currentJson } : {}) })
      .then((res) => res.data.data);
  },
};

export default metaFlowService;
