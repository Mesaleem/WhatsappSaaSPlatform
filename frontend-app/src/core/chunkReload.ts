/**
 * New version after a deploy (2026-10-18, owner report: "a page sometimes goes blank until a hard
 * refresh"). Every page's code is its own file whose name changes on each build; a tab opened
 * before a deploy still asks for the old file, which is gone, and the page could not load. The fix
 * is one plain reload, which fetches the new version. The guard stops a reload loop when the
 * failure has another cause (offline, server down): at most one automatic reload per minute.
 */
const KEY = 'waphub_chunk_reload_at';
const MIN_GAP_MS = 60_000;

/** True for "this page's code file could not be loaded" (Vite / browsers word it differently). */
export function isChunkLoadError(error: unknown): boolean {
  const text = error instanceof Error ? `${error.name} ${error.message}` : String(error ?? '');
  return /Failed to fetch dynamically imported module|error loading dynamically imported module|Importing a module script failed|ChunkLoadError|Unable to preload CSS|Loading (CSS )?chunk .* failed/i.test(text);
}

/** Reloads the page once to pick up the new version. False when it already did so a moment ago. */
export function reloadForNewVersion(): boolean {
  try {
    const last = Number(sessionStorage.getItem(KEY) ?? 0);
    if (Date.now() - last < MIN_GAP_MS) return false;
    sessionStorage.setItem(KEY, String(Date.now()));
  } catch {
    // Storage blocked: reload anyway; without storage there is no loop guard, so only reload once per page life.
    if ((window as Window & { __waphubReloaded?: boolean }).__waphubReloaded) return false;
    (window as Window & { __waphubReloaded?: boolean }).__waphubReloaded = true;
  }
  window.location.reload();
  return true;
}
