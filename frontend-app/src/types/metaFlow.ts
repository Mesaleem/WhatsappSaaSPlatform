/** Meta WhatsApp Flows -- in-chat forms (2026-10-18). See Api\MetaFlowController. */

export type MetaFlowStatus = 'draft' | 'published' | 'deprecated';

export const META_FLOW_CATEGORIES: { value: string; label: string }[] = [
  { value: 'LEAD_GENERATION', label: 'Lead generation' },
  { value: 'CUSTOMER_SUPPORT', label: 'Customer support' },
  { value: 'APPOINTMENT_BOOKING', label: 'Appointment booking' },
  { value: 'SIGN_UP', label: 'Sign up' },
  { value: 'SIGN_IN', label: 'Sign in' },
  { value: 'CONTACT_US', label: 'Contact us' },
  { value: 'SURVEY', label: 'Survey' },
  { value: 'OTHER', label: 'Other' },
];

/** Flow JSON as Meta defines it; kept loose -- the editor accepts any JSON and the backend checks it. */
export interface FlowJson {
  version?: string;
  screens?: FlowScreen[];
  [key: string]: unknown;
}

export interface FlowScreen {
  id: string;
  title?: string;
  terminal?: boolean;
  data?: Record<string, unknown>;
  layout?: { type?: string; children?: FlowComponent[] };
}

export interface FlowComponent {
  type: string;
  name?: string;
  label?: string;
  text?: string;
  required?: boolean;
  'input-type'?: string;
  'data-source'?: { id: string; title: string; description?: string }[];
  'helper-text'?: string;
  children?: FlowComponent[];
  'on-click-action'?: { name: string; next?: { type: string; name: string }; payload?: Record<string, unknown> };
  [key: string]: unknown;
}

export interface MetaFlow {
  id: number;
  name: string;
  categories: string[];
  status: MetaFlowStatus;
  meta_flow_id: string | null;
  first_screen: string | null;
  endpoint_uri: string | null;
  screens: string[];
  local_errors: string[];
  meta_validation_errors: string[] | null;
  synced_at: string | null;
  published_at: string | null;
  updated_at: string;
  flow_json?: FlowJson;
}

export interface MetaFlowPayload {
  name: string;
  categories: string[];
  flow_json: FlowJson | string;
  endpoint_uri?: string | null;
}

export interface MetaFlowDraft {
  name: string;
  category: string;
  flow_json: FlowJson;
  errors: string[];
  provider: string;
}
