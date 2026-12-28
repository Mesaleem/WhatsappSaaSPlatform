import { useEffect, useRef, useState } from 'react';
import { MessageSquare } from 'lucide-react';
import { useAuth } from '../../core/context/AuthContext';
import leadsService, { type FollowUpAudience, type FollowUpPreview, type FollowUpBatch } from '../../services/leadsService';
import mediaService from '../../services/mediaService';
import { extractErrorMessage } from '../../utils/apiError';

export interface FollowUpDraft {
  audience: FollowUpAudience;
  text?: string;
  image?: string | null;
}

export function FollowUpHistory() {
  const [rows, setRows] = useState<FollowUpBatch[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const load = async (change?: { id: number; action: 'pause' | 'resume' | 'stop' }) => {
    if (busy || (change?.action === 'stop' && !window.confirm('Stop this follow-up and cancel remaining messages?'))) return;
    setBusy(true);
    setError('');
    try {
      if (change) await leadsService.controlFollowUp(change.id, change.action);
      setRows(await leadsService.followUps());
    } catch (err) {
      setError(extractErrorMessage(err, 'Could not update follow-ups.'));
    } finally {
      setBusy(false);
    }
  };
  return <details className="mb-4 text-sm" onToggle={e => { if (e.currentTarget.open) void load(); }}>
    <summary className="cursor-pointer font-medium text-emerald-800">WhatsApp follow-up history</summary>
    <div className="mt-2 rounded-xl border bg-white p-4">
      <button type="button" className="font-medium text-emerald-800 underline" disabled={busy} onClick={() => load()}>{busy ? 'Updating…' : 'Refresh latest 20'}</button>
      {error && <p role="alert" className="text-red-700">{error}</p>}
      {!busy && !error && !rows.length && <p>No follow-ups queued yet.</p>}
      {rows.map(row => <div key={row.id} className="mt-2 flex flex-wrap items-center gap-3 border-t pt-3">
        <div className="mr-auto break-words">
          <p className="font-medium">#{row.id} · {row.title} · {row.status}</p>
          <p className="text-xs text-slate-600">{row.sent_count} of {row.total} sent · {row.failed_count} failed · {row.skipped} skipped {row.stop_reason}</p>
        </div>
        {['running', 'paused'].includes(row.status) && <>
          <button type="button" disabled={busy} className="rounded-lg border px-3 py-1" onClick={() => load({ id: row.id, action: row.status === 'paused' ? 'resume' : 'pause' })}>{row.status === 'paused' ? 'Resume' : 'Pause'}</button>
          <button type="button" disabled={busy} className="rounded-lg border px-3 py-1 text-red-700" onClick={() => load({ id: row.id, action: 'stop' })}>Stop</button>
        </>}
      </div>)}
    </div>
  </details>;
}

export function useCanFollowUp() {
  const { user, hasPermission, isSuperAdmin, isReadOnly } = useAuth();
  return !isReadOnly?.() && (isSuperAdmin() || (user?.account?.current_subscription?.engine_type === 'qr'
    && (!user.capabilities || (user.capabilities.crm && user.capabilities.social))
    && ['manage-crm', 'view-all-crm', 'manage-social-leads', 'send-messages'].every(p => hasPermission(p))));
}

export default function LeadFollowUp({ draft, close }: { draft: FollowUpDraft; close: () => void }) {
  const dialog = useRef<HTMLDialogElement>(null);
  const [text, setText] = useState(draft.text ?? '');
  const [image, setImage] = useState(draft.image ?? '');
  const [preview, setPreview] = useState<FollowUpPreview>();
  const [busy, setBusy] = useState<'upload' | 'send'>();
  const [error, setError] = useState('');
  const [receipt, setReceipt] = useState('');
  const [version, refresh] = useState(0);
  const { audience } = draft;
  const limit = image ? 1024 : 4096;
  useEffect(() => {
    const el = dialog.current;
    if (el?.showModal) el.showModal();
    else el?.setAttribute('open', '');
    return () => el?.close?.();
  }, []);
  useEffect(() => {
    let active = true;
    setPreview(undefined);
    setError('');
    leadsService.previewFollowUp(audience).then(data => {
      if (active) setPreview(data);
    }).catch(err => {
      if (active) setError(extractErrorMessage(err, 'Could not check recipients.'));
    });
    return () => { active = false; };
  }, [audience, version]);

  const upload = async (file: File) => {
    setBusy('upload');
    setError('');
    setImage('');
    try {
      const media = await mediaService.upload(file);
      if (media.type === 'image') setImage(media.url);
      else setError('Choose a JPG, PNG or WebP photo.');
    } catch (err) {
      setError(extractErrorMessage(err, 'Could not upload this photo.'));
    } finally {
      setBusy(undefined);
    }
  };
  const send = async () => {
    if (!preview?.count || busy) return;
    const path = image.split('/api/media/social/')[1];
    if (image && !path) {
      setError('Remove the external photo and upload it here to share it.');
      return;
    }
    setBusy('send');
    setError('');
    try {
      const result = await leadsService.sendFollowUp(audience, preview.token, text.trim(), path);
      setReceipt('Queued ' + result.count + ' in batch #' + result.batch_id + '. Check WhatsApp follow-up history in Instant Lead CRM for progress. Eligibility is checked again before each send.');
    } catch (err) {
      setPreview(undefined);
      setError(extractErrorMessage(err, 'Could not confirm the send. Check batch history before trying again.'));
    } finally {
      setBusy(undefined);
    }
  };

  return (
    <dialog ref={dialog} onCancel={e => { e.preventDefault(); if (!busy) close(); }}
      className="m-auto w-full max-w-xl space-y-4 rounded-2xl bg-white p-6 text-sm text-slate-800 shadow-xl backdrop:bg-slate-950/40" aria-labelledby="follow-title">
      <h2 id="follow-title" className="flex items-center gap-2 text-lg font-semibold"><MessageSquare className="h-5 w-5 text-emerald-700" /> WhatsApp follow-up</h2>
      {receipt ? <p role="status" className="rounded-lg bg-emerald-50 p-3">{receipt}</p> : <>
        <div className="space-y-1 rounded-lg bg-slate-50 p-3">
          <strong>{audience.audience === 'all' ? 'All matching leads across all pages' : audience.ids.length + ' selected leads'}</strong>
          <p>Only contacts who agreed to marketing are included. Converted leads, won deals, opt-outs and duplicate numbers are skipped.</p>
          {preview ? <p className="font-semibold text-emerald-800">{preview.count} eligible {preview.count === 1 ? 'number' : 'numbers'} · From +{preview.sender}</p> : !error && <p role="status">Checking recipients…</p>}
          {preview?.count === 0 && <p>Check the contact in CRM Contacts. Only mark “Agreed to receive marketing messages” if the customer has given permission.</p>}
        </div>
        <label className="block font-medium">Message
          <textarea rows={5} value={text} disabled={!!busy} onChange={e => setText(e.target.value)} placeholder="Share the new offer, details and how to enquire."
            className="mt-1 w-full rounded-lg border border-slate-300 p-3 font-normal" />
        </label>
        <p className={text.length > limit ? 'text-red-700' : 'text-slate-500'}>{text.length} / {limit} characters</p>
        {image ? <div className="flex items-center gap-3">
          <img src={image} alt="Follow-up photo" className="h-24 w-24 rounded-lg object-contain" />
          <button type="button" disabled={!!busy} onClick={() => { setImage(''); if (preview) setError(''); }} className="text-rose-700 underline">Remove photo</button>
        </div> : <label className="block font-medium">{busy === 'upload' ? 'Uploading…' : 'Add photo (optional)'}
          <input disabled={!!busy} type="file" accept="image/jpeg,image/png,image/webp" className="mt-2 block w-full"
            onChange={e => { const file = e.target.files?.[0]; if (file) void upload(file); e.target.value = ''; }} />
        </label>}
        <p className="text-xs text-slate-600">Each person gets a separate message. Sending starts once queued, independent of the ad schedule.</p>
        {error && <p role="alert" className="text-red-700">{error}</p>}
      </>}
      <div className="flex flex-wrap justify-end gap-2 border-t pt-4">
        <button type="button" disabled={!!busy} onClick={close} className="rounded-lg border px-4 py-2">{receipt ? 'Done' : 'Cancel'}</button>
        {!receipt && (!preview && error ?
          <button type="button" className="font-medium text-emerald-800" onClick={() => refresh(n => n + 1)}>Refresh audience</button> :
          <button type="button" disabled={!preview?.count || !!busy || !text.trim() || text.length > limit} onClick={send}
            className="rounded-lg bg-emerald-700 px-4 py-2 font-semibold text-white disabled:bg-slate-300">
            {busy === 'send' ? 'Queuing…' : 'Send to ' + (preview?.count ?? 0) + ' on WhatsApp'}
          </button>)}
      </div>
    </dialog>
  );
}
