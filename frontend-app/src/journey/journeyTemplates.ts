import type { JourneyEdge, JourneyGraph, JourneyNode } from '../types/journey';

/**
 * Journey templates and the Create Journey setup (owner request 2026-10-18, like Connexxa): ready
 * journeys to start from, plus an optional consent step. Pure functions -- they only build a graph;
 * the editor adds the End node(s) (ensureEndConnections) and saves it like any other journey.
 */

export const JOURNEY_PURPOSES = [
  { value: 'service_delivery', label: 'Service Delivery' },
  { value: 'customer_support', label: 'Customer Support' },
  { value: 'transaction_payment', label: 'Transaction & Payment' },
  { value: 'identity_kyc', label: 'Identity & KYC Verification', sensitive: true },
  { value: 'marketing', label: 'Marketing & Promotions' },
  { value: 'analytics', label: 'Analytics & Improvement' },
  { value: 'legal', label: 'Legal & Regulatory Obligation' },
  { value: 'security', label: 'Security & Fraud Prevention' },
] as const;

export interface JourneyTemplate {
  id: string;
  title: string;
  category: 'Starter' | 'Sales' | 'Support' | 'Marketing' | 'Utilities';
  description: string;
  build: () => JourneyGraph;
}

let seq = 0;
const id = (prefix: string) => `${prefix}_${Date.now().toString(36)}${(seq++).toString(36)}`;
const node = (type: JourneyNode['type'], x: number, y: number, data: Record<string, unknown>): JourneyNode => ({ id: id(type), type, position: { x, y }, data });
const edge = (source: string, target: string, sourceHandle = 'next'): JourneyEdge => ({ id: id('edge'), source, target, sourceHandle });
const buttons = (...titles: string[]) => titles.map((title, i) => ({ id: `btn_${i + 1}`, title }));

function chain(nodes: JourneyNode[], extraEdges: JourneyEdge[] = []): JourneyGraph {
  const edges: JourneyEdge[] = [];
  for (let i = 0; i < nodes.length - 1; i++) {
    if (nodes[i].type !== 'reply_button') edges.push(edge(nodes[i].id, nodes[i + 1].id));
  }
  return { nodes, edges: [...edges, ...extraEdges] };
}

export const JOURNEY_TEMPLATES: JourneyTemplate[] = [
  {
    id: 'blank',
    title: 'Blank journey',
    category: 'Starter',
    description: 'Start from an empty canvas with just Start and End.',
    build: () => ({ nodes: [node('trigger', 40, 160, {})], edges: [] }),
  },
  {
    id: 'welcome_menu',
    title: 'Welcome menu',
    category: 'Starter',
    description: 'Greets the customer and offers three choices: products, support or talk to us.',
    build: () => {
      const start = node('trigger', 40, 160, {});
      const menu = node('reply_button', 420, 160, { body: 'Hi! 👋 Welcome. How can we help you today?', buttons: buttons('Our products', 'Support', 'Talk to us') });
      const products = node('message', 820, 20, { text: 'Here is what we offer: … (add your products or a catalog link here).' });
      const support = node('message', 820, 200, { text: 'Tell us what went wrong and our team will help you.' });
      const talk = node('message', 820, 380, { text: 'Thanks! Someone from our team will reply here shortly.' });
      return { nodes: [start, menu, products, support, talk], edges: [edge(start.id, menu.id), edge(menu.id, products.id, 'button_1'), edge(menu.id, support.id, 'button_2'), edge(menu.id, talk.id, 'button_3')] };
    },
  },
  {
    id: 'lead_capture',
    title: 'Lead capture',
    category: 'Sales',
    description: 'Asks name and email, saves the lead to your CRM and thanks the customer.',
    build: () =>
      chain([
        node('trigger', 40, 160, {}),
        node('question', 420, 160, { prompt_text: 'Great to hear from you! What is your name?', variable_name: 'customer_name' }),
        node('question', 800, 160, { prompt_text: 'Thanks {{customer_name}}! What is your email address?', variable_name: 'customer_email' }),
        node('message', 1180, 160, { text: 'Thank you, {{customer_name}}. Our team will get in touch with you soon.' }),
        node('save_lead', 1560, 160, { name_variable: 'customer_name', email_variable: 'customer_email' }),
      ]),
  },
  {
    id: 'appointment',
    title: 'Appointment booking',
    category: 'Sales',
    description: 'Collects name and preferred day, offers time slots and confirms the request.',
    build: () => {
      const start = node('trigger', 40, 160, {});
      const name = node('question', 420, 160, { prompt_text: 'Let’s book your appointment. What is your full name?', variable_name: 'customer_name' });
      const day = node('question', 800, 160, { prompt_text: 'Which day suits you? (for example: Monday 21 Oct)', variable_name: 'preferred_day' });
      const slot = node('reply_button', 1180, 160, { body: 'Which time works best?', buttons: buttons('Morning', 'Afternoon', 'Evening') });
      const done = (x: number, y: number, when: string) => node('message', x, y, { text: `Thanks {{customer_name}}! We have noted {{preferred_day}}, ${when}. We will confirm shortly.` });
      const m = done(1580, 20, 'morning');
      const a = done(1580, 200, 'afternoon');
      const e = done(1580, 380, 'evening');
      return {
        nodes: [start, name, day, slot, m, a, e],
        edges: [edge(start.id, name.id), edge(name.id, day.id), edge(day.id, slot.id), edge(slot.id, m.id, 'button_1'), edge(slot.id, a.id, 'button_2'), edge(slot.id, e.id, 'button_3')],
      };
    },
  },
  {
    id: 'support_handover',
    title: 'Support request',
    category: 'Support',
    description: 'Asks what the problem is and tells the customer the team will reply here (answer it from the WhatsApp Inbox).',
    // Built only from nodes the runtime executes (JourneyNodeCatalog::RUNTIME_EXECUTABLE_TYPES), so it can be published.
    build: () =>
      chain([
        node('trigger', 40, 160, {}),
        node('question', 420, 160, { prompt_text: 'Sorry you are facing a problem. Please describe it in a few words.', variable_name: 'issue' }),
        node('message', 800, 160, { text: 'Thanks — we have your message: "{{issue}}". Our support team will reply here shortly.' }),
      ]),
  },
  {
    id: 'feedback',
    title: 'Feedback survey',
    category: 'Marketing',
    description: 'Asks for a rating and a comment, and thanks the customer.',
    build: () => {
      const start = node('trigger', 40, 160, {});
      const rate = node('reply_button', 420, 160, { body: 'How was your experience with us?', buttons: buttons('Excellent', 'Good', 'Not good') });
      const comment = node('question', 820, 160, { prompt_text: 'Thank you! Anything we could do better?', variable_name: 'feedback_comment' });
      const thanks = node('message', 1200, 160, { text: 'Thanks for your feedback — it helps us improve.' });
      return { nodes: [start, rate, comment, thanks], edges: [edge(start.id, rate.id), ...['button_1', 'button_2', 'button_3'].map((h) => edge(rate.id, comment.id, h)), edge(comment.id, thanks.id)] };
    },
  },
];

/**
 * "Take user consent" (Connexxa parity): a Yes / No step right after Start. Yes continues into the
 * journey; No ends it politely. The purpose(s) chosen on the Create Journey dialog are named.
 */
export function withConsent(graph: JourneyGraph, purposeLabels: string[]): JourneyGraph {
  const start = graph.nodes.find((n) => n.type === 'trigger');
  if (!start) return graph;
  const firstEdge = graph.edges.find((e) => e.source === start.id);
  const purpose = purposeLabels.length > 0 ? purposeLabels.join(', ').toLowerCase() : 'this conversation';
  // The consent step sits right of Start (the Start card is tall); the rest of the journey moves right to make room.
  const SHIFT = 400;
  const consent = node('reply_button', start.position.x + 380, start.position.y, {
    body: `Before we continue: we will use the details you share here for ${purpose}. Do you agree?`,
    buttons: buttons('Yes, continue', 'No'),
  });
  const decline = node('message', start.position.x + 380, start.position.y + 460, { text: 'No problem — we will not continue. Message us any time if you change your mind.' });
  const edges = graph.edges.filter((e) => e !== firstEdge);
  edges.push(edge(start.id, consent.id), edge(consent.id, decline.id, 'button_2'));
  if (firstEdge) edges.push(edge(consent.id, firstEdge.target, 'button_1'));
  const moved = graph.nodes.map((n) => (n.id === start.id ? n : { ...n, position: { x: n.position.x + SHIFT, y: n.position.y } }));

  return { ...graph, nodes: [...moved, consent, decline], edges };
}
