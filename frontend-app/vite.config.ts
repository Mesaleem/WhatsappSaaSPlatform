import react from '@vitejs/plugin-react'
import { defineConfig, loadEnv } from 'vite'

export default defineConfig(({ command, mode }) => {
  const plugins = [react()]
  if (command !== 'build') return { plugins }

  // Both URLs are public and compiled into the client. Pin them together only
  // for the WebHubs upload, even when local .env files point to dev services.
  if (mode === 'webhubs') {
    return {
      plugins,
      define: {
        'import.meta.env.VITE_API_BASE_URL': JSON.stringify('https://sahilmoney.in/WebHubs/api'),
        'import.meta.env.VITE_QR_ENGINE_WS_URL': JSON.stringify('https://whatsappsaasplatform.onrender.com'),
      },
    }
  }

  const env = loadEnv(mode, process.cwd(), 'VITE_')
  const local = (url: URL) => ['localhost', '127.0.0.1', '[::1]', '0.0.0.0'].includes(url.hostname)
  const api = env.VITE_API_BASE_URL?.trim()
  if (api && !local(new URL(api, 'https://site.invalid'))) {
    const engine = env.VITE_QR_ENGINE_WS_URL?.trim()
    if (!engine || local(new URL(engine)) || !/^(https|wss):\/\//i.test(engine)) {
      throw new Error('Set a public HTTPS or WSS VITE_QR_ENGINE_WS_URL alongside VITE_API_BASE_URL. For WebHubs use npm run build:webhubs.')
    }
  }
  return { plugins }
})
