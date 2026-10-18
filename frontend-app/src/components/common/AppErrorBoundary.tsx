import { Component, type ErrorInfo, type ReactNode } from 'react';
import { AlertTriangle, Loader2, RefreshCw } from 'lucide-react';
import { isChunkLoadError, reloadForNewVersion } from '../../core/chunkReload';

/**
 * Never a blank screen (2026-10-18). Without a boundary, one error while showing a page unmounts the
 * whole app. Here:
 *  - the page's code could not be loaded (a new version was deployed) -> reload once to get it;
 *  - any other error -> a short message with Reload, and the rest of the app (sidebar, header) stays.
 * `resetKey` (the route) clears the error when the user goes to another page.
 */
interface Props {
  children: ReactNode;
  resetKey?: string;
  /** Full-screen (no app shell around it) or inside the page area. */
  fullScreen?: boolean;
}

interface State {
  error: Error | null;
  reloading: boolean;
  resetKey?: string;
}

export default class AppErrorBoundary extends Component<Props, State> {
  state: State = { error: null, reloading: false, resetKey: this.props.resetKey };

  static getDerivedStateFromError(error: Error): Partial<State> {
    return { error };
  }

  static getDerivedStateFromProps(props: Props, state: State): Partial<State> | null {
    // Moving to another page clears the error.
    if (props.resetKey !== state.resetKey) return { error: null, reloading: false, resetKey: props.resetKey };
    return null;
  }

  componentDidCatch(error: Error, info: ErrorInfo) {
    if (isChunkLoadError(error) && reloadForNewVersion()) {
      this.setState({ reloading: true });
      return;
    }
    console.error('Page error', error, info.componentStack);
  }

  render() {
    const { error, reloading } = this.state;
    if (!error) return this.props.children;

    const wrap = this.props.fullScreen ? 'flex min-h-screen items-center justify-center bg-slate-50 p-6' : 'flex items-center justify-center p-10';

    if (reloading) {
      return (
        <div className={wrap} role="status">
          <p className="flex items-center gap-2 text-sm text-slate-600">
            <Loader2 className="h-4 w-4 animate-spin text-emerald-600" /> Loading the latest version…
          </p>
        </div>
      );
    }

    const newVersion = isChunkLoadError(error);
    return (
      <div className={wrap}>
        <div className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-sm" role="alert">
          <AlertTriangle className="mx-auto h-8 w-8 text-amber-500" />
          <h2 className="mt-3 text-base font-semibold text-slate-900">{newVersion ? 'A new version is available' : 'This page could not be shown'}</h2>
          <p className="mt-1 text-sm text-slate-500">
            {newVersion ? 'Reload to continue with the latest version.' : 'Something went wrong while showing this page. Reloading usually fixes it.'}
          </p>
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="mt-4 inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700"
          >
            <RefreshCw className="h-4 w-4" /> Reload
          </button>
        </div>
      </div>
    );
  }
}
