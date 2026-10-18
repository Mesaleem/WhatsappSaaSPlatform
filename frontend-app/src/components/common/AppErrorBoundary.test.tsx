import { render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import AppErrorBoundary from './AppErrorBoundary';
import { isChunkLoadError } from '../../core/chunkReload';

function Boom({ error }: { error: Error }): never {
  throw error;
}

const chunkError = () => new TypeError('Failed to fetch dynamically imported module: https://app.example.com/assets/AnalyticsPage-abc123.js');

describe('AppErrorBoundary', () => {
  const reload = vi.fn();

  beforeEach(() => {
    sessionStorage.clear();
    reload.mockReset();
    vi.spyOn(console, 'error').mockImplementation(() => undefined);
    Object.defineProperty(window, 'location', { configurable: true, value: { ...window.location, reload } });
  });

  afterEach(() => vi.restoreAllMocks());

  it('recognises a page file that could not be loaded', () => {
    expect(isChunkLoadError(chunkError())).toBe(true);
    expect(isChunkLoadError(new Error('Importing a module script failed.'))).toBe(true);
    expect(isChunkLoadError(new Error('Cannot read properties of undefined'))).toBe(false);
  });

  it('reloads once for a new version instead of going blank, and never loops', () => {
    const { unmount } = render(<AppErrorBoundary><Boom error={chunkError()} /></AppErrorBoundary>);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('status').textContent).toContain('Loading the latest version');
    unmount();

    // The same failure again within a minute (e.g. the server is down): no second reload, a Reload button instead.
    render(<AppErrorBoundary><Boom error={chunkError()} /></AppErrorBoundary>);
    expect(reload).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('alert').textContent).toContain('A new version is available');
    expect(screen.getByRole('button', { name: 'Reload' })).toBeTruthy();
  });

  it('shows a message with Reload for any other error, and clears it on another page', () => {
    const { rerender } = render(
      <AppErrorBoundary resetKey="/analytics"><Boom error={new Error('bad data')} /></AppErrorBoundary>,
    );
    expect(reload).not.toHaveBeenCalled();
    expect(screen.getByRole('alert').textContent).toContain('This page could not be shown');

    rerender(<AppErrorBoundary resetKey="/billing"><p>Billing page</p></AppErrorBoundary>);
    expect(screen.getByText('Billing page')).toBeTruthy();
  });
});
