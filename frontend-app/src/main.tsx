import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import App from './App.tsx'
import { prefetchSiteData, WEBSITE_PATHS } from './website/siteData'
import { preloadWebsitePage } from './website/pageLoaders'
import { AUTH_TOKEN_KEY } from './core/api/axiosInstance'
import { reloadForNewVersion } from './core/chunkReload'

// A page's code (or its CSS) could not be preloaded: a new version was deployed since this tab
// opened. Reload once to get it instead of showing a blank page (2026-10-18).
window.addEventListener('vite:preloadError', (event) => {
  if (reloadForNewVersion()) event.preventDefault()
})

// Website: ask for the content and the page's code right away, in parallel with React starting,
// instead of one after the other — the page shows without a loader.
// ("/" is the dashboard for a signed-in user, so only a guest gets the website there.)
const path = window.location.pathname
let signedIn = false
try {
  signedIn = Boolean(localStorage.getItem(AUTH_TOKEN_KEY))
} catch {
  // storage blocked: treat as a guest
}
if (WEBSITE_PATHS.includes(path) && !(path === '/' && signedIn)) {
  prefetchSiteData()
  preloadWebsitePage(path)
}

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)
