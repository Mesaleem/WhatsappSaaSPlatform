import type { InstitutionType } from '../../types/education';

/**
 * The words the Education screens use for a group of students (2026-12-02): a tuition / coaching centre
 * has batches, a school has classes, a college has courses. Data and API stay the same (education_groups).
 */
export interface InstitutionWords {
  group: string;
  groups: string;
  /** Lower-case, for sentences. */
  groupLower: string;
}

const WORDS: Record<InstitutionType, InstitutionWords> = {
  tuition: { group: 'Batch', groups: 'Batches', groupLower: 'batch' },
  coaching: { group: 'Batch', groups: 'Batches', groupLower: 'batch' },
  school: { group: 'Class', groups: 'Classes', groupLower: 'class' },
  college: { group: 'Course', groups: 'Courses', groupLower: 'course' },
};

export const INSTITUTION_TYPE_LABELS: Record<InstitutionType, string> = {
  tuition: 'Tuition classes',
  coaching: 'Coaching institute',
  school: 'School',
  college: 'College',
};

export function institutionWords(type: InstitutionType | null | undefined): InstitutionWords {
  return WORDS[type ?? 'tuition'] ?? WORDS.tuition;
}
