import type { AdFormat, AdObjective, CreativeOptions } from '../../types/ads';

export const formats: Record<AdFormat, string> = {
  single: 'Single image or video', carousel: 'Carousel', slideshow: 'Slideshow',
  experience: 'Instant Experience', collection: 'Collection', catalog: 'Catalog collection',
  post: 'Use existing Page post', flexible: 'Flexible media',
};
export function availableFormats(objective: AdObjective): AdFormat[] {
  const available: AdFormat[] = ['single', 'slideshow'];
  if (['TRAFFIC', 'SALES', 'AWARENESS', 'APP_PROMOTION', 'LEAD_GENERATION'].includes(objective)) available.push('carousel');
  if (['TRAFFIC', 'SALES', 'AWARENESS'].includes(objective)) available.push('experience', 'collection');
  if (['TRAFFIC', 'SALES'].includes(objective)) available.push('catalog');
  if (['ENGAGEMENT', 'AWARENESS'].includes(objective)) available.push('post');
  if (['SALES', 'APP_PROMOTION'].includes(objective)) available.push('flexible');
  return available;
}
export const isExperience = (format: AdFormat) => ['experience', 'collection', 'catalog'].includes(format);
export const usesUpload = (format: AdFormat) => ['single', 'slideshow', 'experience', 'collection'].includes(format);
export const newCards = (objective: AdObjective) => Array.from({ length: objective === 'APP_PROMOTION' ? 3 : 2 }, () => ({ image_url: '', headline: '', link_url: '' }));

export function creativeOptions(data: CreativeOptions, objective: AdObjective): CreativeOptions {
  const f = data.format ?? 'single';
  return {
    ...(f !== 'single' ? { format: f } : {}),
    ...(objective === 'APP_PROMOTION' ? { application_id: data.application_id } : {}),
    ...(f === 'post' ? { post_id: data.post_id } : {}),
    ...(isExperience(f) ? { canvas_id: data.canvas_id } : {}),
    ...(f === 'collection' ? { elements: data.elements } : {}),
    ...(f === 'flexible' ? { assets: data.assets } : {}),
    ...(f === 'carousel' ? { cards: data.cards } : {}),
  };
}

export function formatError(data: CreativeOptions, objective: AdObjective, link: string, media: string | null, type: string | null): string | null {
  const format = data.format ?? 'single';
  const id = (v?: string) => /^[1-9]\d{0,29}$/.test(v ?? '');
  if (!availableFormats(objective).includes(format)) return 'Choose a format available for this objective.';
  if (objective === 'APP_PROMOTION') {
    if (!id(data.application_id)) return 'Enter the Meta App ID registered for this app.';
    if (!/^https:\/\/(play\.google\.com\/store\/apps\/details\?.*id=[\w.]+|apps\.apple\.com\/(?:[a-z]{2}\/)?app\/(?:[^/]+\/)?id\d+)/i.test(link)) return 'Enter the Google Play or Apple App Store listing URL.';
  }
  if ((format === 'slideshow' || objective === 'VIDEO_VIEWS') && (!media || type !== 'video')) return 'Create a slideshow or upload a video first.';
  if (format === 'post' && !id(data.post_id)) return 'Choose a post from the selected Page.';
  if (isExperience(format) && !id(data.canvas_id)) return 'Select a published Instant Experience.';
  if (isExperience(format) && format !== 'catalog' && !media) return 'Upload a cover image or video.';
  if (format === 'collection' && (!data.elements?.every(id) || data.elements.length !== 4 || new Set(data.elements).size !== 4)) return 'Enter four unique photo element IDs from this Instant Experience.';
  if (format === 'flexible' && (!data.assets || data.assets.length < 2 || data.assets.length > 10 || new Set(data.assets).size !== data.assets.length || !data.assets.every(a => /^(image:[a-f0-9]{32}|video:[1-9]\d{0,29})$/i.test(a)))) return 'Choose 2–10 distinct images or videos from this ad account.';
  if (format === 'carousel' && (!data.cards || data.cards.length < (objective === 'APP_PROMOTION' ? 3 : 2) || data.cards.length > 5 || data.cards.some(card => !card.image_url || !card.headline.trim() || (card.link_url && !/^https:\/\/\S+$/.test(card.link_url))))) return 'Add an image and headline to every card. Optional links must use HTTPS.';
  return null;
}
