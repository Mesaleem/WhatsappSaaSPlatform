import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

import HomeworkTab from '../../components/education/HomeworkTab';
import TimetableModal from '../../components/education/TimetableModal';
import PromoteModal from '../../components/education/PromoteModal';
import { institutionWords } from '../../components/education/institutionWords';
import educationService from '../../services/educationService';
import type { EducationGroup } from '../../types/education';

/** Education phase 2 (2026-12-02): homework, the weekly timetable and year-end promotion. */

vi.mock('../../services/educationService', () => ({
  default: {
    listAnnouncements: vi.fn(), createAnnouncement: vi.fn(),
    timetable: vi.fn(), saveTimetable: vi.fn(), sendTimetable: vi.fn(),
    groupStudents: vi.fn(), promoteGroup: vi.fn(),
  },
}));
const edu = educationService as unknown as Record<string, Mock>;

const group = (id: number, name: string, status = 'active') => ({ id, name, status, kind: 'class', academic_year: null, metadata: null, students_count: 2, created_at: '', updated_at: '' }) as unknown as EducationGroup;
const class9 = group(3, 'Class 9');
const class10 = group(4, 'Class 10');

beforeEach(() => {
  Object.values(edu).forEach((m) => m.mockReset());
});

describe('homework', () => {
  it('sends homework for the chosen class with subject and due date, and lists it', async () => {
    edu.listAnnouncements.mockResolvedValue([]);
    edu.createAnnouncement.mockResolvedValue({ message: 'Sending on WhatsApp now.', data: {} });
    const onToast = vi.fn();
    const user = userEvent.setup();
    render(<HomeworkTab accountKey={null} groups={[class9, class10]} words={institutionWords('school')} canManage readOnly={false} onToast={onToast} />);

    await screen.findByText('No homework sent yet.');
    expect(edu.listAnnouncements).toHaveBeenCalledWith('homework');
    await user.click(screen.getByLabelText('Class 9'));
    await user.type(screen.getByLabelText('Subject'), 'Maths');
    await user.clear(screen.getByLabelText('Due date'));
    await user.type(screen.getByLabelText('Due date'), '2026-12-05');
    await user.type(screen.getByLabelText('Homework details'), 'exercise 4.2');
    await user.click(screen.getByRole('button', { name: 'Send homework' }));

    await waitFor(() =>
      expect(edu.createAnnouncement).toHaveBeenCalledWith(expect.objectContaining({
        kind: 'homework', group_ids: [3], subject: 'Maths', due_date: '2026-12-05', message: 'Dear {name}, exercise 4.2', audience: 'parents',
      })),
    );
    expect(onToast).toHaveBeenCalledWith('Sending on WhatsApp now.');
  });

  it('asks for a class before sending', async () => {
    edu.listAnnouncements.mockResolvedValue([]);
    const user = userEvent.setup();
    render(<HomeworkTab accountKey={null} groups={[class9]} words={institutionWords('school')} canManage readOnly={false} onToast={vi.fn()} />);
    await user.type(screen.getByLabelText('Subject'), 'Maths');
    await user.click(screen.getByRole('button', { name: 'Send homework' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Choose the class this homework is for.');
    expect(edu.createAnnouncement).not.toHaveBeenCalled();
  });
});

describe('timetable', () => {
  it('adds a period, saves the week, then sends it', async () => {
    edu.timetable.mockResolvedValue({ group_id: 3, group_name: 'Class 9', slots: [{ id: 1, day_of_week: 1, start_time: '09:00', end_time: '10:00', subject: 'Maths', teacher: 'Mr. Rao', room: null }] });
    edu.saveTimetable.mockImplementation((_id: number, slots: unknown[]) => Promise.resolve({ message: 'Timetable saved.', data: { group_id: 3, group_name: 'Class 9', slots } }));
    edu.sendTimetable.mockResolvedValue({ message: 'Sending the timetable on WhatsApp now.' });
    const onToast = vi.fn();
    const user = userEvent.setup();
    render(<TimetableModal group={class9} canManage readOnly={false} canSend onClose={vi.fn()} onToast={onToast} />);

    expect(await screen.findByDisplayValue('Maths')).toBeInTheDocument();
    const sendBtn = screen.getByRole('button', { name: /Send on WhatsApp/ });
    await user.click(screen.getByRole('button', { name: /Add period/ }));
    expect(sendBtn).toBeDisabled(); // unsaved changes
    expect(screen.getByLabelText('From 2')).toHaveValue('10:00');
    await user.type(screen.getByLabelText('To 2'), '11:00');
    await user.type(screen.getByLabelText('Subject 2'), 'Science');
    await user.click(screen.getByRole('button', { name: 'Save timetable' }));

    await waitFor(() =>
      expect(edu.saveTimetable).toHaveBeenCalledWith(3, [
        { day_of_week: 1, start_time: '09:00', end_time: '10:00', subject: 'Maths', teacher: 'Mr. Rao', room: null },
        { day_of_week: 1, start_time: '10:00', end_time: '11:00', subject: 'Science', teacher: null, room: null },
      ]),
    );
    expect(onToast).toHaveBeenCalledWith('Timetable saved.');

    await user.selectOptions(screen.getByLabelText('Send timetable to'), 'both');
    await user.click(sendBtn);
    await waitFor(() => expect(edu.sendTimetable).toHaveBeenCalledWith(3, 'both'));
  });

  it('shows the server refusal (an overlap) and is read-only without manage rights', async () => {
    edu.timetable.mockResolvedValue({ group_id: 3, group_name: 'Class 9', slots: [] });
    edu.saveTimetable.mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'Mon 09:30–10:30 overlaps 09:00–10:00.' } } });
    const user = userEvent.setup();
    const { unmount } = render(<TimetableModal group={class9} canManage readOnly={false} canSend={false} onClose={vi.fn()} onToast={vi.fn()} />);
    await screen.findByText('No periods yet.');
    expect(screen.queryByRole('button', { name: /Send on WhatsApp/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /Add period/ }));
    await user.type(screen.getByLabelText('Subject 1'), 'Maths');
    await user.click(screen.getByRole('button', { name: 'Save timetable' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('overlaps');
    unmount();

    edu.timetable.mockResolvedValue({ group_id: 3, group_name: 'Class 9', slots: [{ id: 1, day_of_week: 2, start_time: '09:00', end_time: '10:00', subject: 'Maths', teacher: null, room: null }] });
    render(<TimetableModal group={class9} canManage={false} readOnly={false} canSend onClose={vi.fn()} onToast={vi.fn()} />);
    expect(await screen.findByDisplayValue('Maths')).toBeDisabled();
    expect(screen.queryByRole('button', { name: 'Save timetable' })).not.toBeInTheDocument();
  });
});

describe('promote', () => {
  const students = [
    { id: 10, name: 'Aarav', phone_number: null, admission_number: 'A-1', status: 'active' },
    { id: 11, name: 'Riya', phone_number: null, admission_number: null, status: 'active' },
    { id: 12, name: 'Old', phone_number: null, admission_number: null, status: 'graduated' },
  ];

  it('moves everyone to the next class (no list sent) and archives the old one', async () => {
    edu.groupStudents.mockResolvedValue(students);
    edu.promoteGroup.mockResolvedValue({ message: '2 student(s) moved to Class 10.', data: {} });
    const onDone = vi.fn();
    const user = userEvent.setup();
    render(<PromoteModal group={class9} groups={[class9, class10, group(5, 'Old batch', 'archived')]} onClose={vi.fn()} onDone={onDone} />);

    await screen.findByText('Aarav');
    expect(screen.queryByText('Old')).not.toBeInTheDocument();
    const select = screen.getByLabelText('Move the students to');
    expect(within(select).queryByText('Old batch')).not.toBeInTheDocument();
    expect(within(select).queryByText('Class 9')).not.toBeInTheDocument();
    await user.selectOptions(select, '4');
    await user.click(screen.getByRole('button', { name: 'Promote 2 student(s)' }));
    await waitFor(() => expect(edu.promoteGroup).toHaveBeenCalledWith(3, { to_group_id: 4, archive: true }));
    expect(onDone).toHaveBeenCalledWith('2 student(s) moved to Class 10.');
  });

  it('holds a student back, or marks the rest passed out', async () => {
    edu.groupStudents.mockResolvedValue(students);
    edu.promoteGroup.mockResolvedValue({ message: '1 student(s) marked as passed out.', data: {} });
    const user = userEvent.setup();
    render(<PromoteModal group={class9} groups={[class9, class10]} onClose={vi.fn()} onDone={vi.fn()} />);
    await screen.findByText('Riya');
    await user.click(screen.getByRole('checkbox', { name: /Riya/ }));
    await user.click(screen.getByRole('checkbox', { name: /Archive/ }));
    await user.selectOptions(screen.getByLabelText('Move the students to'), 'graduate');
    expect(screen.getByText(/stop getting fee, attendance and test messages/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Mark 1 passed out' }));
    await waitFor(() => expect(edu.promoteGroup).toHaveBeenCalledWith(3, { to_group_id: null, student_ids: [10], archive: false }));
  });
});
