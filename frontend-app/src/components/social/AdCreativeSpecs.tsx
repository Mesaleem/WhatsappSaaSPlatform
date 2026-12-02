import { Ruler } from 'lucide-react';
import { AD_CREATIVE_SPECS, AD_FILE_LIMITS, type AdPlacement } from '../../types/ads';

/**
 * 2026-12-02 (owner: "what size should the image or video be, like Facebook") — Meta's recommended sizes for the
 * placements the ad runs on (every group for automatic placements), plus a check of the uploaded image:
 * its pixel size and shape, against what those placements want.
 */
export default function AdCreativeSpecs({
  placements,
  imageSize,
  mediaType,
}: {
  /** Empty = automatic placements (all of them). */
  placements: AdPlacement[];
  /** The uploaded image's natural size, when known. */
  imageSize?: { width: number; height: number } | null;
  mediaType?: 'image' | 'video' | null;
}) {
  const rows = placements.length === 0 ? AD_CREATIVE_SPECS : AD_CREATIVE_SPECS.filter((s) => s.placements.some((p) => placements.includes(p)));
  const warnings = imageSize && mediaType !== 'video' ? imageWarnings(imageSize, placements) : [];

  return (
    <details className="rounded-xl border border-slate-200 bg-white text-xs text-slate-600" data-testid="ad-creative-specs" open={warnings.length > 0}>
      <summary className="flex cursor-pointer items-center gap-2 px-3 py-2 font-semibold text-slate-700">
        <Ruler className="h-3.5 w-3.5" /> Image &amp; video sizes for {placements.length === 0 ? 'automatic placements' : 'your placements'}
      </summary>
      <div className="space-y-2 border-t border-slate-100 px-3 py-2">
        {warnings.map((w) => (
          <p key={w} className="rounded-lg bg-amber-50 px-2 py-1.5 font-medium text-amber-800" role="status">
            {w}
          </p>
        ))}
        <div className="overflow-x-auto">
          <table className="w-full min-w-[420px] text-left">
            <thead className="text-[11px] uppercase text-slate-400">
              <tr>
                <th className="py-1 pr-2">Placement</th>
                <th className="py-1 pr-2">Shape</th>
                <th className="py-1 pr-2">Image</th>
                <th className="py-1">Video</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((s) => (
                <tr key={s.group} className="border-t border-slate-100 align-top">
                  <td className="py-1.5 pr-2 font-medium text-slate-700">{s.group}</td>
                  <td className="py-1.5 pr-2">{s.ratio}</td>
                  <td className="py-1.5 pr-2">{s.image}</td>
                  <td className="py-1.5">{s.video}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <ul className="list-disc space-y-0.5 pl-4">
          <li>{AD_FILE_LIMITS.image}</li>
          <li>{AD_FILE_LIMITS.video}</li>
          <li>{AD_FILE_LIMITS.text}</li>
        </ul>
      </div>
    </details>
  );
}

/** What is off about an uploaded image for the chosen placements. */
export function imageWarnings({ width, height }: { width: number; height: number }, placements: AdPlacement[]): string[] {
  const out: string[] = [];
  if (Math.min(width, height) < 600) out.push(`This image is ${width} × ${height} px — Meta wants at least 600 px on each side (1080 px looks sharp).`);
  const ratio = width / height;
  const vertical = ['facebook_stories', 'instagram_stories', 'messenger_stories', 'whatsapp_status', 'facebook_reels', 'instagram_reels'];
  const onlyVertical = placements.length > 0 && placements.every((p) => vertical.includes(p));
  if (onlyVertical && ratio > 0.7) out.push('Stories, Status and Reels are vertical: use a 9:16 image (1080 × 1920 px), or it will be shown with bars.');
  if (!onlyVertical && (ratio > 1.95 || ratio < 0.5)) out.push('This image is very wide or very tall. Feeds show 1:1 (1080 × 1080) or 4:5 (1080 × 1350) best.');
  return out;
}
