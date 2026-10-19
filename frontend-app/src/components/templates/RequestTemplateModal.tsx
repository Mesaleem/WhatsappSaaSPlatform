import { useRef, useState } from 'react';
import { AxiosError } from 'axios';
import { FileText, Loader2, XCircle } from 'lucide-react';
import templateService from '../../services/templateService';
import { useAuth } from '../../core/context/AuthContext';
import type { ApiErrorResponse } from '../../types/auth';
import DismissibleAlert from '../common/DismissibleAlert';
import VariableInserter, { variablesIn } from './VariableInserter';
import AiWriter from '../ai/AiWriter';
import aiService from '../../services/aiService';
import VariableSettings, { variableSettingsError } from './VariableSettings';
import type { TemplateVariableSchemaField } from '../../types/templates';

function extractMessage(err: unknown, fallback: string): string {
  const axiosErr = err as AxiosError<ApiErrorResponse>;
  return axiosErr.response?.data?.message ?? fallback;
}

const inputClass =
  'mt-1.5 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 shadow-sm outline-none transition focus:border-emerald-500 focus:ring-2 focus:ring-emerald-100';

/**
 * Tiered Template Approval Workflow — "Request a Template" modal. A
 * plain Client Admin/User holds `send-messages` but never
 * `manage-templates` (see RolePermissionSeeder), so Template Manager
 * itself is correctly invisible to them — the only self-service path
 * left is MessageTemplateController::submitRequest(), which already
 * existed server-side (routed to pending_agent_review/pending_admin_review
 * purely by the caller's own account.agent_id — see TemplateService::
 * resolveCreationStatus()) but had no frontend form calling it until now.
 * Each {{variable}} gets its settings here too (VariableSettings: label, type,
 * Required / Optional), sent as variables_schema — the client knows which values
 * it will always have. The Agent/Super Admin reviewer can still change them in
 * Template Manager before approving.
 */
export default function RequestTemplateModal({
  onClose,
  onSubmitted,
}: {
  onClose: () => void;
  onSubmitted: (message: string) => void;
}) {
  const [title, setTitle] = useState('');
  const [industryType, setIndustryType] = useState('');
  const [templateBody, setTemplateBody] = useState('');
  const bodyRef = useRef<HTMLTextAreaElement>(null);
  const [variablesSchema, setVariablesSchema] = useState<TemplateVariableSchemaField[]>([]);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // QA fixes (2026-10-14): on the Meta API the template is sent to Meta for approval —
  // Meta needs its category and language.
  const { user } = useAuth();
  const isMeta = user?.account?.current_subscription?.engine_type === 'meta';
  const [category, setCategory] = useState<'MARKETING' | 'UTILITY' | 'AUTHENTICATION'>('UTILITY');
  const [language, setLanguage] = useState('en_US');

  const isValid = title.trim() !== '' && templateBody.trim() !== '';

  const handleSubmit = async () => {
    if (!isValid) {
      setError('Give the template a title and write out the message text.');
      return;
    }
    const settingsError = variableSettingsError(variablesSchema);
    if (settingsError) {
      setError(settingsError);
      return;
    }
    setIsSubmitting(true);
    setError(null);
    try {
      const result = await templateService.submitRequest({
        title: title.trim(),
        industry_type: industryType.trim() || undefined,
        template_body: templateBody.trim(),
        ...(variablesSchema.length > 0 ? { variables_schema: variablesSchema } : {}),
        // Requests are plain text only; attachments are not offered on this form.
        header_type: 'text',
        ...(isMeta ? { category, language } : {}),
      });
      onSubmitted(result.message);
    } catch (err) {
      setError(extractMessage(err, 'Could not submit this template request. Please try again.'));
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
      <div className="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl bg-white p-6 shadow-xl">
        <div className="flex items-center justify-between">
          <h3 className="flex items-center gap-2 text-base font-semibold text-slate-900">
            <FileText className="h-4 w-4 text-emerald-700" />
            {isMeta ? 'Request a Meta template' : 'Request a QR message template'}
          </h3>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-600" disabled={isSubmitting}>
            <XCircle className="h-5 w-5" />
          </button>
        </div>
        <p className="mt-1 text-sm text-slate-500">
          This will be reviewed and approved before you can use it to send alerts.
        </p>

        <div className="mt-4 space-y-4">
          <div>
            <label htmlFor="template-request-title" className="text-sm font-medium text-slate-700">
              Title <span className="text-red-500">*</span>
            </label>
            <input
              id="template-request-title"
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              maxLength={255}
              placeholder="e.g. Payment Received Confirmation"
              className={inputClass}
              autoFocus
            />
          </div>
          {isMeta && (
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2" data-testid="meta-template-fields">
              <div>
                <label htmlFor="template-request-category" className="text-sm font-medium text-slate-700">
                  Category (Meta)
                </label>
                <select id="template-request-category" value={category} onChange={(e) => setCategory(e.target.value as typeof category)} className={inputClass}>
                  <option value="UTILITY">Utility — updates, receipts, reminders</option>
                  <option value="MARKETING">Marketing — offers, promotions</option>
                  <option value="AUTHENTICATION">Authentication — one-time codes</option>
                </select>
                <p className="mt-1 text-xs text-slate-500">Marketing templates count against your monthly marketing limit.</p>
              </div>
              <div>
                <label htmlFor="template-request-language" className="text-sm font-medium text-slate-700">
                  Language
                </label>
                <select id="template-request-language" value={language} onChange={(e) => setLanguage(e.target.value)} className={inputClass}>
                  <option value="en_US">English (US)</option>
                  <option value="en_GB">English (UK)</option>
                  <option value="en">English</option>
                  <option value="hi">Hindi</option>
                  <option value="mr">Marathi</option>
                  <option value="gu">Gujarati</option>
                  <option value="ta">Tamil</option>
                  <option value="te">Telugu</option>
                  <option value="bn">Bengali</option>
                  <option value="kn">Kannada</option>
                  <option value="ml">Malayalam</option>
                  <option value="pa">Punjabi</option>
                  <option value="ur">Urdu</option>
                </select>
                <p className="mt-1 text-xs text-slate-500">After our review it goes to Meta for approval.</p>
              </div>
            </div>
          )}
          <div>
            <label htmlFor="template-request-industry" className="text-sm font-medium text-slate-700">
              Industry / Use Case <span className="font-normal text-slate-400">(optional)</span>
            </label>
            <input
              id="template-request-industry"
              value={industryType}
              onChange={(e) => setIndustryType(e.target.value)}
              maxLength={100}
              placeholder="e.g. E-commerce, Real Estate, Clinic"
              className={inputClass}
            />
          </div>
          <div>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <label htmlFor="template-request-body" className="text-sm font-medium text-slate-700">
                Message Text <span className="text-red-500">*</span>
              </label>
            </div>
            {/* Basic AI writing (every client, own AI credits): fills the title and the message. */}
            <div className="mb-2 mt-1">
              <AiWriter
                label="Write the template with AI"
                promptLabel="What should this template say?"
                placeholder="e.g. Remind a customer that their payment is due, with the amount and due date"
                testId="template-ai"
                generate={async ({ prompt, language }) => {
                  const draft = await aiService.requestTemplateDraft({
                    purpose: [prompt, industryType.trim() ? `Business: ${industryType.trim()}` : '', language !== 'english' ? `Write it in ${language === 'hindi' ? 'Hindi' : 'Hinglish'}.` : '']
                      .filter(Boolean)
                      .join('. '),
                    variable_keys: variablesIn(templateBody),
                  });
                  if (!title.trim()) setTitle(draft.title);
                  setTemplateBody(draft.template_body);
                }}
              />
            </div>
            <textarea
              id="template-request-body"
              ref={bodyRef}
              value={templateBody}
              onChange={(e) => setTemplateBody(e.target.value)}
              rows={5}
              maxLength={4000}
              placeholder="Hi {{customer_name}}, we've received your payment of {{amount}}. Thank you!"
              className={inputClass}
            />
            <VariableInserter value={templateBody} onChange={setTemplateBody} textareaRef={bodyRef} />
            <VariableSettings body={templateBody} value={variablesSchema} onChange={setVariablesSchema} />
            <p className="mt-1 text-xs text-slate-500">
              Use <code className="rounded bg-slate-100 px-1 py-0.5">{'{{variable_name}}'}</code> for anything that
              changes per message, like a customer name or order ID.
            </p>
          </div>
        </div>

        {error && (
          <DismissibleAlert className="mt-4 flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
            <XCircle className="h-4 w-4 flex-shrink-0" />
            {error}
          </DismissibleAlert>
        )}

        <div className="mt-5 flex justify-end gap-2">
          <button
            onClick={onClose}
            disabled={isSubmitting}
            className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
          >
            Cancel
          </button>
          <button
            onClick={() => void handleSubmit()}
            disabled={isSubmitting || !isValid}
            className="flex items-center justify-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-60"
          >
            {isSubmitting ? <Loader2 className="h-4 w-4 animate-spin" /> : <FileText className="h-4 w-4" />}
            Submit Request
          </button>
        </div>
      </div>
    </div>
  );
}
