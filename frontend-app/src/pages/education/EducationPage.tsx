import { useSearchParams } from 'react-router-dom';
import educationService from '../../services/educationService';
import GroupsPanel from '../../components/education/GroupsPanel';
import StudentsPanel from '../../components/education/StudentsPanel';
import AttendancePanel from '../../components/education/AttendancePanel';
import AttendanceHistory from '../../components/education/AttendanceHistory';
import FeesTab from '../../components/education/FeesTab';
import ExamsTab from '../../components/education/ExamsTab';
import AlertsTab from '../../components/education/AlertsTab';
import AnnouncementsTab from '../../components/education/AnnouncementsTab';
import SettingsTab from '../../components/education/SettingsTab';
import EnquiriesTab from '../../components/education/EnquiriesTab';
import HomeworkTab from '../../components/education/HomeworkTab';
import { institutionWords } from '../../components/education/institutionWords';
import type { EducationSettings } from '../../types/education';
import { useEffect, useState } from 'react';
import { hasIndustryModule } from '../../components/layout/industryNav';
import { useIndustryModuleKeys } from '../../components/layout/useIndustryModuleKeys';
import { useEducationContext } from '../../components/education/educationHooks';
import { NoClientSelected, Toast } from '../../components/crm/CrmUi';
import { useCrmQuery, useCrmToast } from '../../components/crm/crmHooks';

type Tab = 'students' | 'enquiries' | 'groups' | 'attendance' | 'history' | 'fees' | 'tests' | 'homework' | 'announcements' | 'alerts' | 'settings';

/**
 * Phase 11 Task 2 — Education landing page, with Students and Classes / Batches kept clearly apart. Each
 * further tab (attendance, fees, tests, announcements, parent alerts) shows only when its module is usable.
 */
export default function EducationPage() {
  const { needsClient, readOnly, canManage, selectedAccountId } = useEducationContext();
  const { toast, show } = useCrmToast();
  const [params, setParams] = useSearchParams();
  // Attendance is its own industry module: its tabs appear only when the backend says it is usable here.
  const { keys } = useIndustryModuleKeys();
  const attendanceUsable = hasIndustryModule(keys, 'education.attendance');
  // Fees is its own module (it also needs the shared billing capability): same rule, same source (the backend's keys).
  const feesUsable = hasIndustryModule(keys, 'education.fees');
  // 2026-10-19 — tests, announcements and parent alerts: own modules, same rule.
  const testsUsable = hasIndustryModule(keys, 'education.exams');
  const announcementsUsable = hasIndustryModule(keys, 'education.announcements');
  const alertsUsable = hasIndustryModule(keys, 'education.alerts');
  const requested = params.get('tab');
  const tab: Tab =
    requested === 'groups' ? 'groups'
    : requested === 'enquiries' ? 'enquiries'
    : attendanceUsable && (requested === 'attendance' || requested === 'history') ? requested
    : feesUsable && requested === 'fees' ? 'fees'
    : testsUsable && requested === 'tests' ? 'tests'
    : announcementsUsable && requested === 'homework' ? 'homework'
    : announcementsUsable && requested === 'announcements' ? 'announcements'
    : alertsUsable && requested === 'alerts' ? 'alerts'
    : requested === 'settings' ? 'settings'
    : 'students';

  // 2026-12-02 — institute type (Batch / Class / Course wording) and UPI details.
  const settingsQuery = useCrmQuery(needsClient ? null : `education-settings:${selectedAccountId ?? 'own'}`, () => educationService.settings(), 'Failed to load the Education settings.');
  const [settings, setSettings] = useState<EducationSettings | null>(null);
  useEffect(() => {
    if (settingsQuery.data) setSettings(settingsQuery.data);
  }, [settingsQuery.data]);
  const words = institutionWords(settings?.institution_type);

  // One read of the class/batch list per client: the Classes tab shows it, the Students tab filters and assigns by it.
  const groupsQuery = useCrmQuery(
    needsClient ? null : `groups:${selectedAccountId ?? 'own'}`,
    () => educationService.listGroups({}, 1, 100),
    'Failed to load classes and batches.',
  );
  const groups = groupsQuery.data?.data ?? [];

  const tabClass = (active: boolean) =>
    `border-b-2 px-4 py-2 text-sm font-medium ${active ? 'border-emerald-600 text-emerald-800' : 'border-transparent text-slate-500 hover:text-slate-700'}`;

  return (
    <div className="p-6">
      <div className="w-full space-y-6">
        <div>
          <h1 className="text-xl font-semibold text-slate-900">Education</h1>
          <p className="mt-1 text-sm text-slate-500">Students and parents, classes or batches, attendance, fees and tests — with WhatsApp alerts, reports and announcements to parents.</p>
        </div>

        {needsClient ? (
          <NoClientSelected what="students and classes" />
        ) : (
          <>
            <div className="flex gap-2 overflow-x-auto border-b border-slate-200" role="tablist">
              <button type="button" role="tab" aria-selected={tab === 'students'} className={tabClass(tab === 'students')} onClick={() => setParams({})}>
                Students
              </button>
              <button type="button" role="tab" aria-selected={tab === 'enquiries'} className={tabClass(tab === 'enquiries')} onClick={() => setParams({ tab: 'enquiries' })}>
                Enquiries
              </button>
              <button type="button" role="tab" aria-selected={tab === 'groups'} className={tabClass(tab === 'groups')} onClick={() => setParams({ tab: 'groups' })}>
                {settings ? words.groups : 'Classes / Batches'}
              </button>
              {attendanceUsable && (
                <>
                  <button type="button" role="tab" aria-selected={tab === 'attendance'} className={tabClass(tab === 'attendance')} onClick={() => setParams({ tab: 'attendance' })}>
                    Attendance
                  </button>
                  <button type="button" role="tab" aria-selected={tab === 'history'} className={tabClass(tab === 'history')} onClick={() => setParams({ tab: 'history' })}>
                    Attendance history
                  </button>
                </>
              )}
              {feesUsable && (
                <button type="button" role="tab" aria-selected={tab === 'fees'} className={tabClass(tab === 'fees')} onClick={() => setParams({ tab: 'fees' })}>
                  Fees
                </button>
              )}
              {testsUsable && (
                <button type="button" role="tab" aria-selected={tab === 'tests'} className={tabClass(tab === 'tests')} onClick={() => setParams({ tab: 'tests' })}>
                  Tests
                </button>
              )}
              {announcementsUsable && (
                <button type="button" role="tab" aria-selected={tab === 'homework'} className={tabClass(tab === 'homework')} onClick={() => setParams({ tab: 'homework' })}>
                  Homework
                </button>
              )}
              {announcementsUsable && (
                <button type="button" role="tab" aria-selected={tab === 'announcements'} className={tabClass(tab === 'announcements')} onClick={() => setParams({ tab: 'announcements' })}>
                  Announcements
                </button>
              )}
              {alertsUsable && (
                <button type="button" role="tab" aria-selected={tab === 'alerts'} className={tabClass(tab === 'alerts')} onClick={() => setParams({ tab: 'alerts' })}>
                  Parent alerts
                </button>
              )}
              <button type="button" role="tab" aria-selected={tab === 'settings'} className={tabClass(tab === 'settings')} onClick={() => setParams({ tab: 'settings' })}>
                Settings
              </button>
            </div>

            {tab === 'students' ? (
              <StudentsPanel accountKey={selectedAccountId} groups={groups} canManage={canManage} readOnly={readOnly} onToast={show} />
            ) : tab === 'enquiries' ? (
              <EnquiriesTab accountKey={selectedAccountId} groups={groups} words={words} canManage={canManage} readOnly={readOnly} onToast={show} />
            ) : tab === 'attendance' ? (
              <AttendancePanel accountKey={selectedAccountId} groups={groups} groupsLoading={groupsQuery.isLoading} canManage={canManage} readOnly={readOnly} onToast={show} />
            ) : tab === 'fees' ? (
              <FeesTab accountKey={selectedAccountId} canManage={canManage} readOnly={readOnly} onToast={show} />
            ) : tab === 'tests' ? (
              <ExamsTab accountKey={selectedAccountId} groups={groups} canManage={canManage} readOnly={readOnly} onToast={show} />
            ) : tab === 'homework' ? (
              <HomeworkTab accountKey={selectedAccountId} groups={groups} words={words} canManage={canManage} readOnly={readOnly} onToast={show} />
            ) : tab === 'announcements' ? (
              <AnnouncementsTab accountKey={selectedAccountId} groups={groups} canManage={canManage} readOnly={readOnly} onToast={show} />
            ) : tab === 'alerts' ? (
              <AlertsTab accountKey={selectedAccountId} canManage={canManage} readOnly={readOnly} onToast={show} />
            ) : tab === 'settings' ? (
              <SettingsTab settings={settings} canManage={canManage} readOnly={readOnly} onSaved={setSettings} onToast={show} />
            ) : tab === 'history' ? (
              <AttendanceHistory accountKey={selectedAccountId} groups={groups} />
            ) : (
              <GroupsPanel
                groups={groups}
                isLoading={groupsQuery.isLoading}
                error={groupsQuery.error}
                canManage={canManage}
                readOnly={readOnly}
                onChanged={groupsQuery.reload}
                canSendTimetable={announcementsUsable}
                onToast={show}
              />
            )}
          </>
        )}
      </div>
      <Toast message={toast} />
    </div>
  );
}
