import axiosInstance from '../core/api/axiosInstance';
import type { CommentAutomationRule, CommentAutomationRulePayload } from '../types/commentRules';

const BASE = '/social/comment-rules';

/**
 * Social Media Marketing & Meta Ads Automation Expansion — Phase 4.
 * Axios service for CommentRulesPage's CRUD.
 */
const commentRulesService = {
  /** 2026-12-05: one page of rules. */
  list(params: { page?: number; perPage?: number } = {}) {
    return axiosInstance
      .get<{ data: CommentAutomationRule[]; current_page: number; last_page: number; total: number; per_page: number }>(BASE, {
        params: { page: params.page ?? 1, per_page: params.perPage ?? 50 },
      })
      .then((res) => ({ rows: res.data.data, page: res.data.current_page, lastPage: res.data.last_page, total: res.data.total, perPage: res.data.per_page }));
  },

  create(payload: CommentAutomationRulePayload) {
    return axiosInstance
      .post<{ message: string; data: CommentAutomationRule }>(BASE, payload)
      .then((res) => res.data);
  },

  update(id: number, payload: Partial<CommentAutomationRulePayload>) {
    return axiosInstance
      .put<{ message: string; data: CommentAutomationRule }>(`${BASE}/${id}`, payload)
      .then((res) => res.data);
  },

  remove(id: number) {
    return axiosInstance.delete<{ message: string }>(`${BASE}/${id}`).then((res) => res.data);
  },
};

export default commentRulesService;
