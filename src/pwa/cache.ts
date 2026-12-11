import { AUTH_KEY } from '../utils/session'

const CACHE_NAME = 'aether-console-offline-v1'
const OFFLINE_DOCUMENT = '/?offline=1'
let preparation: Promise<void> | undefined

function getPwaAssetBase() {
  const path = (window as any).settings?.assets_path
  return path ? new URL(`${path.replace(/\/+$/, '')}/`, location.origin) : new URL(/* @vite-ignore */ '../', import.meta.url)
}

export function prepareOfflineConsole() {
  if (!preparation) {
    preparation = cacheOfflineConsole().catch(error => {
      preparation = undefined
      throw error
    })
  }
  return preparation
}

async function cacheOfflineConsole() {
  if (import.meta.env.DEV) throw new Error('Offline assets require a production build')
  const auth = localStorage.getItem(AUTH_KEY)
  if (!auth || !window.isSecureContext || !('serviceWorker' in navigator) || !('caches' in window)) {
    throw new Error('Offline storage is unavailable')
  }

  const base = getPwaAssetBase()
  const manifestUrl = new URL('app.webmanifest', base)
  if (!document.querySelector('link[rel="manifest"]')) {
    const manifest = document.createElement('link')
    manifest.rel = 'manifest'
    manifest.href = manifestUrl.href
    document.head.append(manifest)
  }
  if (!document.querySelector('link[rel="apple-touch-icon"]')) {
    const icon = document.createElement('link')
    icon.rel = 'apple-touch-icon'
    icon.href = new URL('app-icon-192.png', base).href
    document.head.append(icon)
  }

  await navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' })
  const assetResponse = await fetch(new URL('offline-assets.json', base), { cache: 'no-store' })
  if (!assetResponse.ok) throw new Error('Offline assets are unavailable')
  const files = await assetResponse.json() as string[]
  const assets = files.map(file => new URL(file, base))
  if (base.origin !== location.origin || assets.some(url => !url.href.startsWith(base.href))) {
    throw new Error('Invalid offline asset path')
  }
  const shell = await fetch(new URL('offline.html', base), { cache: 'no-cache' })
  if (!shell.ok || !shell.headers.get('content-type')?.includes('text/html')) {
    throw new Error('Offline document is unavailable')
  }
  const html = (await shell.text()).replace('<head>', `<head><base href="${base.pathname}">`)
  const cache = await caches.open(CACHE_NAME)
  await cache.addAll([...assets, manifestUrl, new URL('app-icon-192.png', base), new URL('app-icon-512.png', base)])
  if (localStorage.getItem(AUTH_KEY) !== auth) return
  await cache.put(OFFLINE_DOCUMENT, new Response(html, {
    headers: { 'Content-Type': 'text/html; charset=utf-8' },
  }))
  await navigator.serviceWorker.ready
}
