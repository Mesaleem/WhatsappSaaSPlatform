import { describe, expect, it } from 'vitest';
import { availableFormats, creativeOptions, formatError, formats } from './creativeOptions';
import { AD_OBJECTIVE_LABELS, type AdObjective } from '../../types/ads';

describe('Meta creative options', () => {
  it('offers all formats through compatible objectives', () => {
    const objectives = Object.keys(AD_OBJECTIVE_LABELS) as AdObjective[];
    expect(new Set(objectives.flatMap(availableFormats))).toEqual(new Set(Object.keys(formats)));
    expect(availableFormats('LEAD_GENERATION')).not.toContain('catalog');
    expect(availableFormats('VIDEO_VIEWS')).toEqual(['single', 'slideshow']);
    expect(availableFormats('SALES')).toContain('flexible');
    expect(availableFormats('ENGAGEMENT')).toContain('post');
  });

  it('drops unrelated identifiers on reuse and switches', () => {
    const spec = { post_id: '78', assets: ['video:45'], application_id: '45', canvas_id: '103', elements: ['1','2','3','4'] };
    expect(creativeOptions({ ...spec, format: 'post' }, 'ENGAGEMENT')).toEqual({ format: 'post', post_id: '78' });
    expect(creativeOptions({ ...spec, format: 'catalog' }, 'SALES')).toEqual({ format: 'catalog', canvas_id: '103' });
    expect(creativeOptions({ ...spec, format: 'single' }, 'LEAD_GENERATION')).toEqual({});
  });

  it('requires a published experience and four unique non-cover images for collection ads', () => {
    const settings = { format: 'collection' as const, canvas_id: '120', elements: ['21', '22', '23', '24'] };
    expect(formatError(settings, 'TRAFFIC', '', 'https://site.test/main.jpg', 'image')).toBeNull();
    expect(formatError({ ...settings, elements: ['1', '1', '2', '3'] }, 'SALES', '', 'cover', 'image')).toMatch(/unique/);
    expect(formatError(settings, 'SALES', '', null, null)).toMatch(/cover/);
  });

  it('validates cards, video and app destinations', () => {
    const cards = [{ headline: '1 BHK', image_url: 'https://example.test/a' }, { headline: '2 BHK', image_url: 'https://example.test/b' }];
    expect(formatError({ format: 'carousel', cards }, 'TRAFFIC', 'https://example.test', null, null)).toBeNull();
    expect(formatError({ format: 'slideshow' }, 'AWARENESS', '', 'image', 'image')).toMatch(/video/);
    expect(formatError({ format: 'slideshow' }, 'VIDEO_VIEWS', '', 'movie', 'video')).toBeNull();
    expect(formatError({ application_id: '999' }, 'APP_PROMOTION', 'https://play.google.com/store/apps/details?id=org.example', null, null)).toBeNull();
  });
});
