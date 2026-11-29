/*
 * Service worker dos apps (SEUPOS, SEUPOS Food, SEUPDV) — Fases 16 a 18.
 * - Guarda o "casco" do app (index.html e os arquivos de /assets) para abrir mesmo sem internet.
 * - Nunca guarda respostas da API (/api, /sanctum): dados vivos vêm do servidor; o SEUPDV guarda o que precisa
 *   no IndexedDB, por conta própria.
 * - Navegação: tenta a rede; sem rede, entrega o index.html guardado (o app abre e mostra que está off-line).
 */
const VERSION = 'v3'
const SHELL = `shell-${VERSION}`
const ASSETS = `assets-${VERSION}`

/** Guarda o index.html e os arquivos que ele carrega (JS/CSS com hash) para a primeira abertura off-line já funcionar. */
async function precache() {
  const shell = await caches.open(SHELL)
  const assets = await caches.open(ASSETS)
  const response = await fetch('/', { cache: 'reload' })
  const html = await response.clone().text()
  await shell.put('/', response)
  const files = [...html.matchAll(/(?:src|href)="(\/assets\/[^"]+)"/g)].map((m) => m[1])
  // Todas as telas (inclusive as carregadas sob demanda): lista gerada no build (vite.config.ts → precache.json).
  const all = await fetch('/precache.json', { cache: 'reload' }).then((r) => (r.ok ? r.json() : [])).catch(() => [])
  await assets.addAll([...new Set([...files, ...all, '/brand/logo-256.png'])])
}

self.addEventListener('install', (event) => {
  event.waitUntil(precache().then(() => self.skipWaiting()))
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => ![SHELL, ASSETS].includes(k)).map((k) => caches.delete(k)))).then(() => self.clients.claim()),
  )
})

self.addEventListener('fetch', (event) => {
  const request = event.request
  if (request.method !== 'GET') return
  const url = new URL(request.url)
  if (url.origin !== self.location.origin || url.pathname.startsWith('/api') || url.pathname.startsWith('/sanctum')) return

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request)
        .then((response) => {
          const copy = response.clone()
          caches.open(SHELL).then((cache) => cache.put('/', copy))
          return response
        })
        .catch(() => caches.match('/')),
    )
    return
  }
  // Arquivos com hash no nome (/assets) e imagens da marca: cache primeiro.
  if (url.pathname.startsWith('/assets/') || url.pathname.startsWith('/brand/') || url.pathname.startsWith('/apps/')) {
    event.respondWith(
      caches.match(request).then((hit) => hit ?? fetch(request).then((response) => {
        if (response.ok) {
          const copy = response.clone()
          caches.open(ASSETS).then((cache) => cache.put(request, copy))
        }
        return response
      })),
    )
  }
})
