import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// Dev: proxy para o Laravel (mesma origem => cookies do Sanctum funcionam)
export default defineConfig({
  plugins: [react()],
  server: {
    host: '127.0.0.1',
    port: 5173,
    proxy: {
      '/api': { target: 'http://127.0.0.1:8001', changeOrigin: false },
      '/sanctum': { target: 'http://127.0.0.1:8001', changeOrigin: false },
    },
  },
})
