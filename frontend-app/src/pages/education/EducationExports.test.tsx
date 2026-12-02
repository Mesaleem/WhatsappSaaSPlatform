import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import axiosInstance from '../../core/api/axiosInstance';
import educationService from '../../services/educationService';
import StudentsPanel from '../../components/education/StudentsPanel';
import EnquiriesTab from '../../components/education/EnquiriesTab';
import FeeReportsPanel from '../../components/education/FeeReportsPanel';
import AttendancePanel from '../../components/education/AttendancePanel';
import ExamsTab from '../../components/education/ExamsTab';
import { institutionWords } from '../../components/education/institutionWords';
import { makeGroup, makeSheet, makeSheetStudent, makeStudent, paginated } from '../../test/educationFixtures';
import type { EducationExam } from '../../types/education';

/** 2026-12-02 — Education exports: each list's Export button downloads with the filters on screen. */

vi.mock('../../core/api/axiosInstance', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../services/educationService', () => ({
  default: {
    listStudents: vi.fn(), listGroups: vi.fn(), listEnquiries: vi.fn(), attendanceSheet: vi.fn(), listExams: vi.fn(), examResults: vi.fn(),
  },
}));
const edu = educationService as unknown as Record<string, Mock>;
const get = axiosInstance.get as Mock;

const class5 = makeGroup({ id: 5, name: 'Class 5' });
const exam: EducationExam = { id: 9, group_id: 5, group_name: 'Class 5', name: 'Unit Test 1', subject: null, exam_date: '2026-11-10', max_marks: 50, results_sent_at: null, marked_count: 1 };

beforeEach(() => {
  Object.values(edu).forEach((m) => m.mockReset());
  get.mockReset();
  edu.listGroups.mockResolvedValue({ data: [class5] });
  get.mockResolvedValue({ data: new Blob(['a']), headers: { 'content-disposition': 'attachment; filename="x.csv"' } });
  URL.createObjectURL = vi.fn(() => 'blob:x');
  URL.revokeObjectURL = vi.fn();
});

/** Open the export menu named `label` (inside `scope`) and pick CSV or Excel; returns the GET call. */
async function exportVia(label: RegExp, format: 'CSV' | 'Excel', scope: HTMLElement = document.body) {
  const user = userEvent.setup();
  await user.click(within(scope).getByRole('button', { name: label }));
  await user.click(within(scope).getByRole('menuitem', { name: new RegExp(format) }));
  await waitFor(() => expect(get).toHaveBeenCalled());
  return get.mock.calls[get.mock.calls.length - 1];
}

describe('Education exports', () => {
  it('students: exports the filtered list (status, class), even for a read-only viewer', async () => {
    edu.listStudents.mockResolvedValue(paginated([makeStudent({ id: 1 })]));
    render(<StudentsPanel accountKey={null} groups={[class5]} canManage={false} readOnly onToast={vi.fn()} />);
    await screen.findByTestId('student-row-1');
    fireEvent.change(screen.getByLabelText('Filter by status'), { target: { value: 'active' } });
    fireEvent.change(screen.getByLabelText('Filter by class or batch'), { target: { value: '5' } });

    const call = await exportVia(/^Export/, 'Excel');
    expect(call).toEqual(['/industry/education/students/export', { params: { status: 'active', group_id: 5, format: 'xlsx' }, responseType: 'blob' }]);
  });

  it('enquiries: exports with the status filter', async () => {
    edu.listEnquiries.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 20 });
    render(<EnquiriesTab accountKey={null} groups={[class5]} words={institutionWords('school')} canManage readOnly={false} onToast={vi.fn()} />);
    await screen.findByText('No enquiries yet.');
    fireEvent.change(screen.getByLabelText('Filter by status'), { target: { value: 'contacted' } });

    const call = await exportVia(/^Export/, 'CSV');
    expect(call).toEqual(['/industry/education/enquiries/export', { params: { status: 'contacted', format: 'csv' }, responseType: 'blob' }]);
  });

  it('enquiry form marks its required fields in red', async () => {
    edu.listEnquiries.mockResolvedValue({ data: [], current_page: 1, last_page: 1, total: 0, per_page: 20 });
    const user = userEvent.setup();
    render(<EnquiriesTab accountKey={null} groups={[class5]} words={institutionWords('school')} canManage readOnly={false} onToast={vi.fn()} />);
    await user.click(await screen.findByRole('button', { name: /Add enquiry/ }));
    const marks = screen.getByRole('dialog').querySelectorAll('span.text-red-500');
    expect(marks).toHaveLength(3);
  });

  it('fees: exports fees due by status, and payments by date range and method', async () => {
    render(<FeeReportsPanel />);
    const panel = screen.getByTestId('fee-reports');
    fireEvent.change(screen.getByLabelText('Fees due status'), { target: { value: 'overdue' } });
    let call = await exportVia(/Export fees due/, 'CSV', panel);
    expect(call).toEqual(['/industry/education/fee-dues/export', { params: { status: 'overdue', format: 'csv' }, responseType: 'blob' }]);
    // One class only.
    await screen.findByRole('option', { name: 'Class 5' });
    fireEvent.change(screen.getByLabelText('Fees due class'), { target: { value: '5' } });
    call = await exportVia(/Export fees due/, 'CSV', panel);
    expect(call).toEqual(['/industry/education/fee-dues/export', { params: { status: 'overdue', group_id: '5', format: 'csv' }, responseType: 'blob' }]);

    fireEvent.change(screen.getByLabelText('Payments from'), { target: { value: '2026-11-01' } });
    fireEvent.change(screen.getByLabelText('Payments to'), { target: { value: '2026-11-30' } });
    fireEvent.change(screen.getByLabelText('Payment method'), { target: { value: 'upi' } });
    call = await exportVia(/Export payments/, 'Excel', panel);
    expect(call).toEqual(['/industry/education/fee-payments/export', { params: { from: '2026-11-01', to: '2026-11-30', payment_method: 'upi', format: 'xlsx' }, responseType: 'blob' }]);
  });

  it('fees: a reversed payment range disables the export', () => {
    render(<FeeReportsPanel />);
    fireEvent.change(screen.getByLabelText('Payments from'), { target: { value: '2026-11-30' } });
    fireEvent.change(screen.getByLabelText('Payments to'), { target: { value: '2026-11-01' } });
    expect(screen.getByRole('button', { name: /Export payments/ })).toBeDisabled();
    expect(screen.getByRole('alert').textContent).toMatch(/on or after/);
  });

  it('attendance: exports the chosen class’s register for the date range, capped at 366 days', async () => {
    edu.attendanceSheet.mockResolvedValue(makeSheet([makeSheetStudent({ student_id: 1, name: 'Asha' })]));
    render(<AttendancePanel accountKey={null} groups={[class5]} groupsLoading={false} canManage readOnly={false} onToast={vi.fn()} />);
    expect(screen.queryByTestId('attendance-register-export')).toBeNull();
    fireEvent.change(screen.getByLabelText(/class \/ batch/i), { target: { value: '5' } });
    const box = await screen.findByTestId('attendance-register-export');
    expect(box.querySelectorAll('span.text-red-500')).toHaveLength(2);

    fireEvent.change(within(box).getByLabelText('Register from'), { target: { value: '2025-01-01' } });
    fireEvent.change(within(box).getByLabelText('Register to'), { target: { value: '2026-11-30' } });
    expect(within(box).getByRole('button', { name: /Export register/ })).toBeDisabled();
    expect(within(box).getByRole('alert').textContent).toMatch(/366 days/);

    fireEvent.change(within(box).getByLabelText('Register from'), { target: { value: '2026-11-01' } });
    const call = await exportVia(/Export register/, 'CSV', box);
    expect(call).toEqual(['/industry/education/groups/5/attendance/export', { params: { from: '2026-11-01', to: '2026-11-30', format: 'csv' }, responseType: 'blob' }]);
  });

  it('exams: exports one test’s marks from its marks sheet', async () => {
    edu.listExams.mockResolvedValue([exam]);
    edu.examResults.mockResolvedValue({ exam, students: [{ student_id: 1, name: 'Asha', admission_number: null, marks: 40, absent: false, remarks: null }] });
    const user = userEvent.setup();
    render(<ExamsTab accountKey={null} groups={[class5]} canManage={false} readOnly onToast={vi.fn()} />);
    await user.click(await screen.findByRole('button', { name: 'View marks' }));
    await screen.findByTestId('marks-sheet');

    const call = await exportVia(/Export marks/, 'Excel');
    expect(call).toEqual(['/industry/education/exams/9/results/export', { params: { format: 'xlsx' }, responseType: 'blob' }]);
  });
});
