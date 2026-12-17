const shellName = 'trifold-shell-__CACHE_VERSION__'
const shellAssets = __SHELL_ASSETS__

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(shellName).then((cache) => cache.addAll(shellAssets)))
})

// Let an update activate naturally after all tabs using the old shell have closed.
self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const keys = await caches.keys()
    await Promise.all(keys.filter((key) => key.startsWith('trifold-shell-') && key !== shellName)
      .map((key) => caches.delete(key)))
    await self.clients.claim()
  })())
})

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url)
  if (event.request.method !== 'GET' || url.origin !== self.location.origin) return

  if (event.request.mode === 'navigate' && url.pathname === '/') {
    event.respondWith((async () => {
      const cache = await caches.open(shellName)
      return await cache.match('/index.html') ?? fetch(event.request)
    })())
    return
  }
  if (shellAssets.includes(url.pathname)) {
    event.respondWith((async () => {
      const cache = await caches.open(shellName)
      return await cache.match(url.pathname) ?? fetch(event.request)
    })())
  }
})
