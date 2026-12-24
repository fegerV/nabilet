import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { VitePWA } from 'vite-plugin-pwa'

export default defineConfig({
  // Относительные пути от <base href>: сервер подставляет <base> в каждую
  // HTML-оболочку (`/` при установке в корень, `/sub/` при установке в
  // подкаталог). Динамические import("./Chunk...") и карта зависимостей Vite
  // резолвятся от import.meta.url, а не от <base>, поэтому работают и на
  // /event/:slug/seats, и на /sub/event/:slug/seats. При base '/' подкаталог
  // был бы недоступен: /assets/... уходил бы на корень домена.
  base: './',
  plugins: [
    vue(),
    VitePWA({
      registerType: 'autoUpdate',
      includeAssets: ['favicon.svg'],
      manifest: {
        name: 'Nabilet',
        short_name: 'Nabilet',
        description: 'Билеты на мероприятия',
        theme_color: '#1a1024',
        background_color: '#1a1024',
        display: 'standalone',
        start_url: '/',
        scope: '/',
        icons: [
          { src: '/pwa-icon-192.jpg', sizes: '192x192', type: 'image/jpeg' },
          { src: '/pwa-icon-512.jpg', sizes: '512x512', type: 'image/jpeg' },
          { src: '/pwa-icon-512.jpg', sizes: '512x512', type: 'image/jpeg', purpose: 'any maskable' },
        ],
      },
      workbox: {
        // Кэшируем только статику (собранные ассеты). API и HTML — network-first
        // или вообще мимо кэша, чтобы покупка всегда шла в сеть.
        globPatterns: ['**/*.{js,css,html,svg,png,jpg,jpeg,webp,woff,woff2}'],
        navigateFallback: 'index.html',
        runtimeCaching: [
          {
            // Афиша/события — можно читать офлайн: долгий кэш.
            urlPattern: ({ url }) => url.pathname.includes('/api/v1/events') || url.pathname.includes('/api/v1/storefront'),
            handler: 'StaleWhileRevalidate',
            options: {
              cacheName: 'content-cache',
              expiration: { maxEntries: 100, maxAgeSeconds: 60 * 60 * 24 },
            },
          },
          {
            // Постеры и изображения — офлайн-просмотр.
            urlPattern: ({ request }) => request.destination === 'image',
            handler: 'CacheFirst',
            options: {
              cacheName: 'image-cache',
              expiration: { maxEntries: 200, maxAgeSeconds: 60 * 60 * 24 * 30 },
            },
          },
        ],
      },
    }),
  ],
  resolve: {
    alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) },
  },
  build: {
    outDir: 'dist',
    emptyOutDir: true,
    chunkSizeWarningLimit: 900,
  },
})
