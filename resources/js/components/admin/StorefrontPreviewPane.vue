<script setup lang="ts">
/**
 * Один экран предпросмотра витрины в конструкторе.
 *
 * Раньше вкладка «Предпросмотр» показывала только текущую ширину админки, и
 * мобильная раскладка карточек в ней не была видна. Теперь конструктор
 * показывает два настоящих экрана рядом: телефон (принудительно мобильные
 * карточки) и компьютер (колонки из настроек). Устройство передаётся вниз через
 * provide, поэтому `EventCard` и `PosterGridWidget` не угадывают его по ширине
 * окна админки.
 */
import { computed, provide } from 'vue'
import SectionShell from '@/components/storefront/widgets/SectionShell.vue'
import { isFlushWidget, widgetComponent } from '@/components/storefront/widgets/index'
import { STOREFRONT_PREVIEW_DEVICE, type StorefrontPreviewDevice } from '@/lib/storefrontPreview'
import type { StorefrontConfig, StorefrontSection } from '@/lib/storefront'

const props = defineProps<{
  config: StorefrontConfig
  device: StorefrontPreviewDevice
  label: string
  previewVars: Record<string, string>
  previewMode: 'light' | 'dark'
}>()

provide(STOREFRONT_PREVIEW_DEVICE, props.device)

const sections = computed<StorefrontSection[]>(() => props.config.sections.filter((section) => section.visible))
const isMobile = computed(() => props.device === 'mobile')
</script>

<template>
  <section class="flex min-w-0 flex-col overflow-hidden rounded-xl border border-line bg-surface">
    <div class="flex items-center justify-between gap-3 border-b border-line px-3.5 py-2.5">
      <p class="text-xs font-semibold text-content">{{ label }}</p>
      <span class="text-2xs text-subtle">{{ isMobile ? 'до 600 px' : 'от 1024 px' }}</span>
    </div>

    <div
      class="preview-viewport"
      :class="[previewMode === 'dark' ? 'dark' : '', isMobile ? 'preview-viewport--mobile' : 'preview-viewport--desktop']"
      :style="previewVars"
      :data-preview-surface="config.theme.surface"
      :data-preview-mode="previewMode"
    >
      <div class="preview-canvas" :class="isMobile ? 'preview-canvas--mobile' : 'preview-canvas--desktop'">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3">
          <span class="flex min-w-0 items-center gap-2.5">
            <img
              v-if="config.branding.logoUrl"
              :src="config.branding.logoUrl"
              :alt="config.branding.name"
              class="h-8 w-auto max-w-24 object-contain"
            >
            <span v-else class="grid h-8 w-8 flex-none place-items-center rounded-lg bg-brand-500 text-sm font-bold text-brand-on">
              {{ config.branding.logoMark || config.branding.name.slice(0, 1) }}
            </span>
            <span class="min-w-0">
              <span class="block break-words text-sm font-bold text-content">{{ config.branding.name }}</span>
              <span class="block break-words text-2xs text-subtle">{{ config.branding.tagline }}</span>
            </span>
          </span>

          <span v-if="!isMobile" class="hidden flex-wrap gap-3 text-xs text-muted sm:flex">
            <span v-for="(item, index) in config.header.nav" :key="index">{{ item.label }}</span>
          </span>

          <span class="flex flex-none gap-2 text-xs text-subtle">
            <span v-if="config.header.showSearch">⌕</span>
            <span v-if="config.header.showCart">◯ Корзина</span>
            <span v-if="config.header.showThemeToggle">☾</span>
          </span>
        </header>

        <template v-for="section in sections" :key="section.id">
          <SectionShell
            v-if="widgetComponent(section.type)"
            :title="section.title"
            :subtitle="section.subtitle"
            :flush="isFlushWidget(section.type)"
          >
            <component :is="widgetComponent(section.type)" :section="section" />
          </SectionShell>
        </template>
        <p v-if="!sections.length" class="py-16 text-center text-sm text-subtle">
          Все секции скрыты — витрина пустая.
        </p>

        <footer class="border-t border-line px-4 py-5 text-xs text-subtle">
          <div :class="isMobile ? 'mb-4 grid gap-4' : 'mb-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4'">
            <div v-for="(column, index) in config.footer.columns" :key="index">
              <p class="mb-2 text-sm font-semibold text-content">{{ column.title }}</p>
              <p v-for="(link, linkIndex) in column.links" :key="linkIndex" class="mt-1">{{ link.label }}</p>
            </div>
          </div>
          <p>{{ config.footer.text }}</p>
          <p class="mt-2 flex flex-wrap gap-3">
            <span v-for="(link, index) in config.footer.links" :key="index">{{ link.label }}</span>
            <span v-for="(link, index) in config.footer.social" :key="`s${index}`" class="text-brand-500">{{ link.label }}</span>
          </p>
        </footer>
      </div>
    </div>
  </section>
</template>

<style scoped>
.preview-viewport {
  min-width: 0;
  overflow-x: hidden;
  overflow-y: auto;
  background: rgb(var(--canvas));
}

.preview-viewport--mobile {
  max-height: 720px;
}

.preview-viewport--desktop {
  max-height: 720px;
}

.preview-canvas {
  min-width: 0;
  background: rgb(var(--canvas));
}

.preview-canvas--mobile {
  width: 100%;
  max-width: 390px;
  margin: 0 auto;
}

.preview-canvas--desktop {
  width: 100%;
}
</style>
