import { useState } from 'react';
import adsService from '../../services/adsService';
import mediaService from '../../services/mediaService';
import type { AdFormat, AdObjective, CreativeLibrary, CreativeOptions } from '../../types/ads';
import { availableFormats, formats, isExperience, newCards } from './creativeOptions';

const input = 'mt-1 block w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal';
const button = 'rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-800 disabled:opacity-50';

function Library({ connection, kind, onSelect }: { connection?: number | null; kind: CreativeLibrary; onSelect: (id: string) => void }) {
  const [items, setItems] = useState<{ id: string; name: string }[]>();
  const [note, setNote] = useState('');
  const name = { adimages: 'images', advideos: 'videos', published_posts: 'Page posts', canvases: 'Instant Experiences' }[kind];
  async function load() {
    if (!connection) return;
    setNote('Loading…');
    try {
      const rows = await adsService.creativeAssets(connection, kind);
      setItems(rows); setNote(rows.length ? '' : 'No matching assets found.');
    } catch { setNote('Could not load this library. Check access or enter the ID below.'); }
  }
  return <div className="min-w-0 space-y-1">
    <button type="button" disabled={!connection || note === 'Loading…'} onClick={load} className={button}>Browse {name}</button>
    {note && <p role="status">{note}</p>}
    {!!items?.length && <select aria-label={'Choose from ' + name} className={input} value="" onChange={e => onSelect(e.target.value)}>
      <option value="" disabled>Choose from {name}</option>
      {items.map(item => <option value={item.id} key={item.id}>{item.name} · {item.id}</option>)}
    </select>}
  </div>;
}

// Build the MP4 on device. A slideshow follows the existing video upload path.
async function makeSlides(files: File[]) {
  if (files.length < 3 || files.length > 7) throw new Error('Choose 3–7 photos together.');
  if (!window.MediaRecorder || !MediaRecorder.isTypeSupported('video/mp4') || !window.createImageBitmap)
    throw new Error('This browser cannot create MP4 files. Upload an existing slideshow video instead.');
  const canvas = document.createElement('canvas');
  canvas.width = canvas.height = 1080;
  const ctx = canvas.getContext('2d')!;
  const stream = canvas.captureStream(24);
  const chunks: Blob[] = [];
  try {
    const recorder = new MediaRecorder(stream, { mimeType: 'video/mp4', videoBitsPerSecond: 4000000 });
    recorder.ondataavailable = e => { if (e.data.size) chunks.push(e.data); };
    const stopped = new Promise<void>(resolve => { recorder.onstop = () => resolve(); });
    for (const file of files) {
      const image = await createImageBitmap(file);
      const scale = 1080 / Math.max(image.width, image.height);
      const w = image.width * scale, h = image.height * scale;
      if (recorder.state === 'inactive') recorder.start();
      ctx.fillStyle = '#101828'; ctx.fillRect(0, 0, 1080, 1080);
      ctx.drawImage(image, (1080 - w) / 2, (1080 - h) / 2, w, h);
      image.close();
      for (let i = 0; i < 20; i++) {
        ctx.fillRect(0, 0, 1, 1);
        await new Promise(resolve => setTimeout(resolve, 100));
      }
    }
    recorder.stop();
    await stopped;
    if (!chunks.length) throw new Error('Video creation failed. Upload an existing MP4 instead.');
    return new File(chunks, 'slideshow.mp4', { type: 'video/mp4' });
  } finally { stream.getTracks().forEach(track => track.stop()); }
}

export default function CreativeFormatPicker({ options, objective, account, page, change, busy, setBusy, setVideo }: {
  options: CreativeOptions; objective: AdObjective; account: number | null; page: number | null;
  change: (value: CreativeOptions) => void; busy: boolean; setBusy: (v: boolean) => void; setVideo: (url: string) => void;
}) {
  const [error, setError] = useState('');
  const format = options.format ?? 'single';
  const cards = options.cards ?? [];
  const assets = options.assets ?? [];
  const patch = (value: CreativeOptions) => change({ ...options, ...value });
  const select = (f: AdFormat) => {
    setError('');
    change({ application_id: options.application_id, format: f, ...(f === 'carousel' ? { cards: newCards(objective) } : {}) });
  };
  const upload = async (files: File[], index?: number) => {
    if (!files.length || busy) return;
    setBusy(true); setError('');
    try {
      const result = await mediaService.upload(index === undefined ? await makeSlides(files) : files[0]);
      if (index === undefined && result.type === 'video') setVideo(result.url);
      else if (index !== undefined && result.type === 'image') patch({ cards: cards.map((c, i) => i === index ? { ...c, image_url: result.url } : c) });
      else setError('Choose a supported media file.');
    } catch (err) { setError(err instanceof Error && !('response' in err) ? err.message : 'Upload failed. Please retry.'); }
    finally { setBusy(false); }
  };
  const add = (value: string) => { if (!assets.includes(value) && assets.length < 10) patch({ assets: [...assets, value] }); };
  return <fieldset className="min-w-0 space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700" disabled={busy}>
    <label className="block font-semibold">Ad format
      <select className={input} aria-label="Ad format" value={format} onChange={e => select(e.target.value as AdFormat)}>
        {availableFormats(objective).map(f => <option value={f} key={f}>{formats[f]}</option>)}
      </select>
    </label>
    {objective === 'APP_PROMOTION' && <label className="block">Meta App ID<input className={input} inputMode="numeric" value={options.application_id ?? ''} onChange={e => patch({ application_id: e.target.value.trim() })} />
      <span className="text-xs">Use an app connected to this ad account. We target mobile devices for the store you choose.</span></label>}
    {format === 'post' && <>
      <Library connection={page} kind="published_posts" onSelect={post_id => patch({ post_id })} />
      <label className="block">Published post ID<input className={input} value={options.post_id ?? ''} onChange={e => patch({ post_id: e.target.value.trim() })} /></label>
      <p className="text-xs">Uses the original Page post, including its media and text.</p>
    </>}
    {isExperience(format) && <>
      <Library connection={page} kind="canvases" onSelect={canvas_id => patch({ canvas_id, elements: [] })} />
      <label className="block">Published Instant Experience ID<input className={input} value={options.canvas_id ?? ''} onChange={e => patch({ canvas_id: e.target.value.trim(), elements: [] })} /></label>
      {format === 'catalog' && <p>Choose an existing photo-first storefront with a product set enabled for feed display and a footer. Its catalog supplies the products.</p>}
      {format === 'collection' && <label className="block">Four photo element IDs, separated by commas
        <input className={input} placeholder="101,102,103,104" value={options.elements?.join(',') ?? ''} onChange={e => patch({ elements: e.target.value.split(',').map(s => s.trim()) })} />
        <span className="text-xs">Use four non-cover photos from this experience. The ad uses a square crop from each.</span>
      </label>}
    </>}
    {format === 'flexible' && <>
      <p className="text-xs">Choose 2–10 media assets from this account. Meta chooses the combination shown to each viewer.</p>
      <Library connection={account} kind="adimages" onSelect={id => add('image:' + id)} />
      <Library connection={account} kind="advideos" onSelect={id => add('video:' + id)} />
      <label className="block">Selected assets · one per line<textarea className={input} placeholder="image:hash or video:ID" rows={3} value={assets.join('\n')} onChange={e => patch({ assets: e.target.value ? e.target.value.split('\n') : [] })} /></label>
    </>}
    {format === 'slideshow' && <label className="block">Create video from photos
      <input type="file" accept="image/jpeg,image/png,image/webp" className={input} multiple onChange={e => { void upload(Array.from(e.target.files ?? [])); e.target.value = ''; }} />
      <span className="text-xs">Select 3–7 photos together. Each appears for two seconds. You can also upload an MP4 below.</span>
    </label>}
    {format === 'carousel' && <>
      {cards.map((card, i) => {
        const update = (fields: Partial<typeof card>) => patch({ cards: cards.map((c, n) => i === n ? { ...c, ...fields } : c) });
        return <div className="space-y-2 rounded-xl border border-slate-200 bg-white p-3" key={i}>
          <div className="flex items-center justify-between"><strong>Card {i + 1}</strong>
            <button type="button" disabled={cards.length <= (objective === 'APP_PROMOTION' ? 3 : 2)} className="text-xs text-red-700 disabled:hidden" onClick={() => patch({ cards: cards.filter((_, n) => n !== i) })}>Remove card</button></div>
          {card.image_url && <img className="h-24 w-24 rounded-lg object-cover" src={card.image_url} alt={'Card ' + (i + 1)} />}
          <input className="w-full text-xs" type="file" aria-label={'Card ' + (i + 1) + ' image'} accept="image/jpeg,image/png,image/webp" onChange={e => { void upload(Array.from(e.target.files ?? []), i); e.target.value = ''; }} />
          <input className={input} aria-label={'Card ' + (i + 1) + ' headline'} placeholder="Card headline" value={card.headline} maxLength={100} onChange={e => update({ headline: e.target.value })} />
          {!['APP_PROMOTION', 'LEAD_GENERATION'].includes(objective) && <input className={input} aria-label={'Card ' + (i + 1) + ' link'} placeholder="Optional HTTPS link for this card" value={card.link_url ?? ''} onChange={e => update({ link_url: e.target.value.trim() })} />}
        </div>;
      })}
      <button type="button" disabled={cards.length >= 5} className={button} onClick={() => patch({ cards: [...cards, { image_url: '', headline: '' }] })}>+ Add card</button>
    </>}
    {busy && <p role="status">Preparing media…</p>}
    {error && <p role="alert" className="text-red-700">{error}</p>}
  </fieldset>;
}
