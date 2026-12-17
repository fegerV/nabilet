import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { VitePWA } from 'vite-plugin-pwa'

export default defineConfig({
  // Абсолютные пути от корня: приложение монтируется и на /, и на под-путях
  // вроде /event/:slug/seats. С base './' динамические import("./Chunk...") ломаются
  // на SEO-страницах (резолвятся относительно под-пути → 404 → пустой #app).
  base: '/',
  plugins: [
    vue(),
    VitePWA({
      registerType: 'autoUpdate',
      includeAssets: ['favicon.svg', 'robots.txt'],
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
        navigateFallback: '/index.html',
        runtimeCaching: [
          {
            // Афиша/события — можно читать офлайн: долгий кэш.
            urlPattern: ({ url }) => url.pathname.startsWith('/api/v1/events') || url.pathname.startsWith('/api/v1/storefront'),
            handler: 'StaleWhileRevalidate',
            options: {
              cacheName: 'content-cache',
              expiration: { maxEntries: 100, maxAgeSeconds: 60 * 60 * 24 },
            },
          },
          {
            // Покупка — только онлайн: короткий сетевой кэш.
            urlPattern: ({ url }) => url.pathname.startsWith('/api/v1/'),
            handler: 'NetworkFirst',
            options: {
              cacheName: 'api-cache',
              expiration: { maxEntries: 50, maxAgeSeconds: 60 },
              networkTimeoutSeconds: 10,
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
