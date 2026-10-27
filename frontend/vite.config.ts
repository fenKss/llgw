import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// В docker-сети запросы идут через nginx, который проксирует
// /v1, /admin, /health в PHP-FPM. При локальном запуске без docker
// можно переопределить API_PROXY_TARGET.
const target = process.env.API_PROXY_TARGET ?? 'http://localhost:8100';

export default defineConfig({
  plugins: [react()],
  server: {
    host: '0.0.0.0',
    port: 3000,
    strictPort: true,
    proxy: {
      '/admin': { target, changeOrigin: true },
      '/v1': { target, changeOrigin: true },
      '/health': { target, changeOrigin: true },
    },
  },
});
