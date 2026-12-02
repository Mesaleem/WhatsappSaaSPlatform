import axios from 'axios';
import axiosInstance from '../core/api/axiosInstance';
import type {
  AttendanceHistory,
  AttendanceHistoryFilters,
  AttendanceSaveResult,
  AttendanceSheet,
  AttendanceStatus,
  EducationEnvelope,
  EducationGroup,
  EducationPaginated,
  EducationStudent,
  GroupPayload,
  StudentFilters,
  StudentPayload,
  FeeItem,
  FeeItemPayload,
  FeePaymentPage,
  FeePaymentResult,
  AssignFeePayload,
  RecordPaymentPayload,
  StudentFee,
  StudentFeeLedger,
  AlertSettings,
  AlertSettingsResponse,
  AnnouncementPayload,
  AnnouncementAudience,
  AnnouncementKind,
  GroupStudentRow,
  GroupTimetable,
  PromotePayload,
  TimetableSlot,
  EducationAlertRow,
  EducationAnnouncement,
  EducationExam,
  ExamPayload,
  ExamSheet,
  StudentImportResult,
  EducationSettings,
  PublicFee,
  EducationEnquiry,
  EnquiryPayload,
  EnquiryStatus,
  AdmitPayload,
  PublicEnquiryForm,
} from '../types/education';

/**
 * Phase 11 Task 2 — thin client over /api/industry/education/*. One method per endpoint, no business
 * rules (duplicates, tenant ownership, permissions, subscription are the server's).
 *
 * Tenant: never sends account_id. A Super Admin's / Agent's selected client is appended by
 * axiosInstance's interceptor (TenantContext → setSelectedAccountId), like every other page.
 */
const BASE = '/industry/education';

// The parents' fee page has no login: a plain client without the app's auth / tenant interceptors.
const publicApi = axios.create({ baseURL: axiosInstance.defaults.baseURL, headers: { Accept: 'application/json' } });

const educationService = {
  listStudents(filters: StudentFilters, page = 1, perPage = 20) {
    const params: Record<string, unknown> = { page, per_page: perPage };
    if (filters.search?.trim()) params.search = filters.search.trim();
    if (filters.status) params.status = filters.status;
    if (filters.group_id) params.group_id = filters.group_id;
    return axiosInstance.get<EducationPaginated<EducationStudent>>(`${BASE}/students`, { params }).then((res) => res.data);
  },
  createStudent(payload: StudentPayload) {
    return axiosInstance.post<EducationEnvelope<EducationStudent>>(`${BASE}/students`, payload).then((res) => res.data);
  },
  updateStudent(id: number, payload: Partial<StudentPayload>) {
    return axiosInstance.patch<EducationEnvelope<EducationStudent>>(`${BASE}/students/${id}`, payload).then((res) => res.data);
  },
  listGroups(filters: { kind?: string; status?: string; search?: string } = {}, page = 1, perPage = 100) {
    const params: Record<string, unknown> = { page, per_page: perPage };
    if (filters.kind) params.kind = filters.kind;
    if (filters.status) params.status = filters.status;
    if (filters.search?.trim()) params.search = filters.search.trim();
    return axiosInstance.get<EducationPaginated<EducationGroup>>(`${BASE}/groups`, { params }).then((res) => res.data);
  },
  createGroup(payload: GroupPayload) {
    return axiosInstance.post<EducationEnvelope<EducationGroup>>(`${BASE}/groups`, payload).then((res) => res.data);
  },
  updateGroup(id: number, payload: GroupPayload) {
    return axiosInstance.patch<EducationEnvelope<EducationGroup>>(`${BASE}/groups/${id}`, payload).then((res) => res.data);
  },

  /** The class's students (GET /groups/{id}), for choosing who is held back when promoting. */
  groupStudents(id: number) {
    return axiosInstance.get<{ data: { students: GroupStudentRow[] } }>(`${BASE}/groups/${id}`).then((res) => res.data.data.students);
  },
  promoteGroup(id: number, payload: PromotePayload) {
    return axiosInstance.post<{ message: string; data: { moved: number; graduated: number; archived: boolean } }>(`${BASE}/groups/${id}/promote`, payload).then((res) => res.data);
  },
  timetable(groupId: number) {
    return axiosInstance.get<{ data: GroupTimetable }>(`${BASE}/groups/${groupId}/timetable`).then((res) => res.data.data);
  },
  saveTimetable(groupId: number, slots: TimetableSlot[]) {
    return axiosInstance.put<{ message: string; data: GroupTimetable }>(`${BASE}/groups/${groupId}/timetable`, { slots }).then((res) => res.data);
  },
  sendTimetable(groupId: number, audience: AnnouncementAudience) {
    return axiosInstance.post<{ message: string }>(`${BASE}/groups/${groupId}/timetable/send`, { audience }).then((res) => res.data);
  },

  // ---------------------------------------------------------------- attendance (Phase 11 Task 3)
  attendanceSheet(groupId: number, date: string) {
    return axiosInstance.get<{ data: AttendanceSheet }>(`${BASE}/groups/${groupId}/attendance`, { params: { date } }).then((res) => res.data.data);
  },
  /** One request for the whole sheet — transactional and idempotent server-side. */
  saveAttendance(groupId: number, date: string, records: Array<{ student_id: number; status: AttendanceStatus }>) {
    return axiosInstance.put<AttendanceSaveResult>(`${BASE}/groups/${groupId}/attendance`, { date, records }).then((res) => res.data);
  },
  studentAttendance(studentId: number, filters: AttendanceHistoryFilters = {}, page = 1, perPage = 31) {
    const params: Record<string, unknown> = { page, per_page: perPage };
    if (filters.group_id) params.group_id = filters.group_id;
    if (filters.from) params.from = filters.from;
    if (filters.to) params.to = filters.to;
    return axiosInstance.get<AttendanceHistory>(`${BASE}/students/${studentId}/attendance`, { params }).then((res) => res.data);
  },

  // ---------------------------------------------------------------- fees (Phase 11 Task 4)
  listFeeItems(filters: { status?: string; search?: string } = {}, page = 1, perPage = 100) {
    const params: Record<string, unknown> = { page, per_page: perPage };
    if (filters.status) params.status = filters.status;
    if (filters.search?.trim()) params.search = filters.search.trim();
    return axiosInstance.get<EducationPaginated<FeeItem>>(`${BASE}/fee-items`, { params }).then((res) => res.data);
  },
  createFeeItem(payload: FeeItemPayload) {
    return axiosInstance.post<EducationEnvelope<FeeItem>>(`${BASE}/fee-items`, payload).then((res) => res.data);
  },
  updateFeeItem(id: number, payload: Partial<FeeItemPayload>) {
    return axiosInstance.patch<EducationEnvelope<FeeItem>>(`${BASE}/fee-items/${id}`, payload).then((res) => res.data);
  },
  /** The student's charges with server-computed paid / outstanding / status, plus totals. */
  studentFees(studentId: number) {
    return axiosInstance.get<StudentFeeLedger>(`${BASE}/students/${studentId}/fees`).then((res) => res.data);
  },
  assignFee(studentId: number, payload: AssignFeePayload) {
    return axiosInstance.post<EducationEnvelope<StudentFee>>(`${BASE}/students/${studentId}/fees`, payload).then((res) => res.data);
  },
  /** The idempotency key makes a retried submission return the original payment instead of a second one. */
  recordFeePayment(studentId: number, feeId: number, payload: RecordPaymentPayload) {
    return axiosInstance.post<FeePaymentResult>(`${BASE}/students/${studentId}/fees/${feeId}/payments`, payload).then((res) => res.data);
  },
  studentFeePayments(studentId: number, page = 1, perPage = 20) {
    return axiosInstance.get<FeePaymentPage>(`${BASE}/students/${studentId}/fee-payments`, { params: { page, per_page: perPage } }).then((res) => res.data);
  },

  // ---------------------------------------------------------------- import (2026-10-19)
  /** The sample Excel (or CSV) file with the import columns and three example rows. */
  importTemplate(format: 'xlsx' | 'csv' = 'xlsx') {
    return axiosInstance.get<Blob>(`${BASE}/students/import-template`, { params: format === 'csv' ? { format } : {}, responseType: 'blob' }).then((res) => res.data);
  },
  importStudents(file: File) {
    const body = new FormData();
    body.append('file', file);
    return axiosInstance.post<StudentImportResult>(`${BASE}/students/import`, body).then((res) => res.data);
  },

  // ---------------------------------------------------------------- tests & results (2026-10-19)
  listExams(groupId?: number | null) {
    return axiosInstance.get<{ data: EducationExam[] }>(`${BASE}/exams`, { params: groupId ? { group_id: groupId } : {} }).then((res) => res.data.data);
  },
  createExam(payload: ExamPayload) {
    return axiosInstance.post<EducationEnvelope<EducationExam>>(`${BASE}/exams`, payload).then((res) => res.data);
  },
  deleteExam(id: number) {
    return axiosInstance.delete<{ message: string }>(`${BASE}/exams/${id}`).then((res) => res.data);
  },
  examResults(id: number) {
    return axiosInstance.get<{ data: ExamSheet }>(`${BASE}/exams/${id}/results`).then((res) => res.data.data);
  },
  saveExamResults(id: number, records: Array<{ student_id: number; marks: number | null; absent: boolean; remarks: string | null }>) {
    return axiosInstance.put<{ message: string; data: ExamSheet }>(`${BASE}/exams/${id}/results`, { records }).then((res) => res.data);
  },
  sendExamResults(id: number) {
    return axiosInstance.post<{ message: string }>(`${BASE}/exams/${id}/send`).then((res) => res.data);
  },

  // ---------------------------------------------------------------- parent alerts (2026-10-19)
  // 2026-12-02 — institute type and UPI details.
  settings() {
    return axiosInstance.get<{ data: EducationSettings }>(`${BASE}/settings`).then((res) => res.data.data);
  },
  saveSettings(payload: EducationSettings) {
    return axiosInstance.put<{ message: string; data: EducationSettings }>(`${BASE}/settings`, payload).then((res) => res.data);
  },
  // 2026-12-02 — admission enquiries.
  listEnquiries(status: EnquiryStatus | '' = '', page = 1, perPage = 20) {
    const params: Record<string, unknown> = { page, per_page: perPage };
    if (status) params.status = status;
    return axiosInstance.get<EducationPaginated<EducationEnquiry>>(`${BASE}/enquiries`, { params }).then((res) => res.data);
  },
  createEnquiry(payload: EnquiryPayload) {
    return axiosInstance.post<{ message: string; data: EducationEnquiry }>(`${BASE}/enquiries`, payload).then((res) => res.data);
  },
  admitEnquiry(id: number, payload: AdmitPayload) {
    return axiosInstance.post<{ message: string; data: { student_id: number; enquiry: EducationEnquiry } }>(`${BASE}/enquiries/${id}/admit`, payload).then((res) => res.data);
  },
  setEnquiryStatus(id: number, status: Exclude<EnquiryStatus, 'converted'>, reason?: string) {
    return axiosInstance.post<{ message: string; data: EducationEnquiry }>(`${BASE}/enquiries/${id}/status`, { status, reason }).then((res) => res.data);
  },
  publicEnquiryForm(token: string) {
    return publicApi.get<{ data: PublicEnquiryForm }>(`/public/enquiry/${encodeURIComponent(token)}`).then((res) => res.data.data);
  },
  submitPublicEnquiry(token: string, payload: EnquiryPayload & { website?: string }) {
    return publicApi.post<{ message: string }>(`/public/enquiry/${encodeURIComponent(token)}`, payload).then((res) => res.data);
  },
  publicFee(token: string) {
    return publicApi.get<{ data: PublicFee }>(`/public/fees/${encodeURIComponent(token)}`).then((res) => res.data.data);
  },
  alertSettings() {
    return axiosInstance.get<AlertSettingsResponse>(`${BASE}/alerts/settings`).then((res) => res.data);
  },
  saveAlertSettings(settings: Partial<AlertSettings>) {
    return axiosInstance.put<{ message: string; data: AlertSettings }>(`${BASE}/alerts/settings`, settings).then((res) => res.data);
  },
  listAlerts(filters: { type?: string; status?: string } = {}, page = 1, perPage = 20) {
    const params: Record<string, unknown> = { page, per_page: perPage };
    if (filters.type) params.type = filters.type;
    if (filters.status) params.status = filters.status;
    return axiosInstance.get<EducationPaginated<EducationAlertRow>>(`${BASE}/alerts`, { params }).then((res) => res.data);
  },
  sendReportNow(from: string, to: string) {
    return axiosInstance.post<{ message: string }>(`${BASE}/alerts/report-now`, { from, to }).then((res) => res.data);
  },

  // ---------------------------------------------------------------- announcements (2026-10-19)
  listAnnouncements(kind?: AnnouncementKind) {
    return axiosInstance.get<{ data: EducationAnnouncement[] }>(`${BASE}/announcements`, { params: kind ? { kind } : {} }).then((res) => res.data.data);
  },
  announcementGroups() {
    return axiosInstance.get<{ data: Array<{ id: number; name: string; group_type: string | null }> }>(`${BASE}/announcements/groups`).then((res) => res.data.data);
  },
  createAnnouncement(payload: AnnouncementPayload) {
    const body = new FormData();
    body.append('kind', payload.kind);
    body.append('audience', payload.audience);
    body.append('message', payload.message);
    payload.group_ids.forEach((id) => body.append('group_ids[]', String(id)));
    if (payload.file) body.append('file', payload.file);
    if (payload.contact_group_id) body.append('contact_group_id', String(payload.contact_group_id));
    if (payload.subject) body.append('subject', payload.subject);
    if (payload.due_date) body.append('due_date', payload.due_date);
    return axiosInstance.post<{ message: string; data: EducationAnnouncement }>(`${BASE}/announcements`, body).then((res) => res.data);
  },
};

export default educationService;
