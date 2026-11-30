import { defineConfig } from 'vitest/config'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'
import type { Plugin } from 'vite'

/**
 * Lista de todos os arquivos do build (JS/CSS das telas, inclusive as carregadas sob demanda), para o service worker
 * guardar tudo na instalação e os apps (SEUPOS/SEUPDV) abrirem qualquer tela sem internet.
 */
const precacheList = (): Plugin => ({
  name: 'erp-precache-list',
  apply: 'build',
  generateBundle(_, bundle) {
    const files = Object.keys(bundle).filter((f) => f.startsWith('assets/')).map((f) => `/${f}`).sort()
    this.emitFile({ type: 'asset', fileName: 'precache.json', source: JSON.stringify(files) })
  },
})

// Valores padrão = desenvolvimento direto na máquina (API 8001, front 5173).
// No Docker (docker-compose.app.yml) as variáveis VITE_* mudam host, porta e destino da API.
const port = Number(process.env.VITE_PORT ?? 5173)
const apiTarget = process.env.VITE_PROXY_TARGET ?? 'http://127.0.0.1:8001'

// Dev: proxy para o Laravel (mesma origem => cookies do Sanctum funcionam).
export default defineConfig({
  plugins: [react(), tailwindcss(), precacheList()],
  server: {
    host: process.env.VITE_HOST ?? '127.0.0.1',
    port,
    strictPort: true,
    proxy: {
      '/api': { target: apiTarget, changeOrigin: false },
      '/sanctum': { target: apiTarget, changeOrigin: false },
    },
  },
  test: {
    environment: 'jsdom',
    setupFiles: ['./src/test/setup.ts'],
    include: ['src/**/*.test.{ts,tsx}'],
    css: false,
    // Testes de tela digitam como uma pessoa (user-event); numa máquina carregada passam dos 5 s padrão.
    testTimeout: 15_000,
  },
})
