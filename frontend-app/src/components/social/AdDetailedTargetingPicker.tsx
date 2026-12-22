import { useEffect, useRef, useState } from 'react';
import { Loader2, Search, X } from 'lucide-react';
import adsService from '../../services/adsService';
import { extractErrorMessage } from '../../utils/apiError';
import {
  AD_TARGETING_CATEGORY_LABELS,
  type AdDetailedTargeting,
  type AdTargetingCategory,
  type AdTargetingOption,
} from '../../types/ads';

const people = new Intl.NumberFormat('en-IN', { notation: 'compact', maximumFractionDigits: 1 });

/**
 * 2026-12-02 (owner: "who to target — jobs, like Facebook") — Facebook-style detailed targeting: search Meta's
 * interests, job titles and employers as you type and pick exact options (Meta ids). A person matching ANY
 * picked option is in the audience, as in Facebook's default.
 */
export default function AdDetailedTargetingPicker({ value, onChange, suggestions = [] }: {
  value: AdDetailedTargeting;
  onChange: (next: AdDetailedTargeting) => void;
  suggestions?: string[];
}) {
  const [category, setCategory] = useState<AdTargetingCategory>('interests');
  const [query, setQuery] = useState('');
  const [results, setResults] = useState<AdTargetingOption[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const seq = useRef(0);

  useEffect(() => {
    const mine = ++seq.current;
    const q = query.trim();
    setResults([]);
    setError(null);
    setLoading(q.length >= 2);
    if (q.length < 2) return;
    const timer = setTimeout(() => {
      Promise.resolve()
        .then(() => adsService.targetingSearch(category, q))
        .then((rows) => {
          if (mine !== seq.current) return;
          setResults(rows);
          setError(null);
        })
        .catch((err: unknown) => {
          if (mine === seq.current) setError(extractErrorMessage(err, 'Could not search Meta targeting.'));
        })
        .finally(() => {
          if (mine === seq.current) setLoading(false);
        });
    }, 400);
    return () => clearTimeout(timer);
  }, [query, category]);

  const picked = (Object.keys(AD_TARGETING_CATEGORY_LABELS) as AdTargetingCategory[]).flatMap((c) => (value[c] ?? []).map((item) => ({ ...item, category: c })));

  const add = (option: AdTargetingOption) => {
    const current = value[category] ?? [];
    if (current.some((i) => i.id === option.id)) return;
    onChange({ ...value, [category]: [...current, { id: option.id, name: option.name }] });
    setQuery('');
    setResults([]);
  };

  const remove = (c: AdTargetingCategory, id: string) => onChange({ ...value, [c]: (value[c] ?? []).filter((i) => i.id !== id) });

  return (
    <div className="space-y-2" data-testid="ad-detailed-targeting">
      {picked.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {picked.map((item) => (
            <span key={`${item.category}:${item.id}`} className="inline-flex items-center gap-1 rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-900">
              {item.name}
              <span className="text-indigo-500">· {AD_TARGETING_CATEGORY_LABELS[item.category]}</span>
              <button type="button" onClick={() => remove(item.category, item.id)} aria-label={`Remove ${item.name}`} className="rounded-full p-0.5 hover:bg-indigo-100">
                <X className="h-3 w-3" />
              </button>
            </span>
          ))}
        </div>
      )}
      {suggestions.length > 0 && (
        <div className="flex flex-wrap items-center gap-2 text-xs">
          <span className="text-slate-600">AI suggestions without a unique match. Click to search Meta.</span>
          {suggestions.map(term => (
            <button key={term} type="button" className="inline-flex items-center gap-1 rounded-full border border-slate-300 px-2 py-1 hover:bg-slate-50"
              onClick={() => { setCategory('interests'); setQuery(term); }}>
              <Search className="h-3 w-3" />{term}
            </button>
          ))}
        </div>
      )}
      <div className="flex flex-col gap-2 sm:flex-row">
        <select
          aria-label="Targeting type"
          value={category}
          onChange={(e) => setCategory(e.target.value as AdTargetingCategory)}
          className="rounded-lg border border-slate-300 px-3 py-2 text-sm sm:w-40"
        >
          {(Object.keys(AD_TARGETING_CATEGORY_LABELS) as AdTargetingCategory[]).map((c) => (
            <option key={c} value={c}>
              {AD_TARGETING_CATEGORY_LABELS[c]}
            </option>
          ))}
        </select>
        <div className="relative flex-1">
          <Search className="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
          <input
            type="text"
            aria-label="Search detailed targeting"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={category === 'work_positions' ? 'e.g. Teacher, Software Engineer, Doctor' : category === 'work_employers' ? 'e.g. Infosys, Tata' : 'e.g. Real estate, Fitness, Education'}
            className="w-full rounded-lg border border-slate-300 py-2 pl-9 pr-3 text-sm"
          />
          {loading && <Loader2 className="absolute right-3 top-2.5 h-4 w-4 animate-spin text-slate-400" />}
        </div>
      </div>
      {error && <p className="text-xs font-medium text-red-600">{error}</p>}
      {results.length > 0 && (
        <ul className="max-h-56 overflow-auto rounded-lg border border-slate-200 bg-white shadow-sm" role="listbox" aria-label="Targeting suggestions">
          {results.map((option) => (
            <li key={option.id}>
              <button type="button" onClick={() => add(option)} className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-emerald-50">
                <span>
                  <span className="font-medium text-slate-800">{option.name}</span>
                  {option.path && <span className="block text-[11px] text-slate-500">{option.path}</span>}
                </span>
                {option.audience_lower != null && (
                  <span className="whitespace-nowrap text-xs text-slate-500">
                    {people.format(option.audience_lower)}
                    {option.audience_upper != null ? ` – ${people.format(option.audience_upper)}` : '+'} people
                  </span>
                )}
              </button>
            </li>
          ))}
        </ul>
      )}
      {query.trim().length >= 2 && !loading && !error && results.length === 0 && <p className="text-xs text-slate-500">No matches in Meta for “{query.trim()}”.</p>}
    </div>
  );
}
