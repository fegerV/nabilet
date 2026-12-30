<script setup lang="ts">
/**
 * Подборка: карусель или сетка выбранных событий.
 *
 * Использует ту же карточку `EventCard`, что и афиша: статус продаж, цена,
 * возраст и избранное не могут разойтись между виджетами. На телефоне слайды
 * карусели занимают всю доступную ширину — горизонтальная карточка не сжимается
 * до нечитаемой; в сетке на телефоне одна колонка, на планшете две, на десктопе три.
 */
import { computed, inject, onMounted } from 'vue'
import EventCard from '@/components/storefront/EventCard.vue'
import { useCatalogStore } from '@/stores/catalog'
import { setting } from '@/lib/storefront'
import type { StorefrontSection } from '@/lib/storefront'
import {
  STOREFRONT_PREVIEW_DEVICE,
  type StorefrontPreviewDevice,
} from '@/lib/storefrontPreview'

const props = defineProps<{ section: StorefrontSection }>()

const catalog = useCatalogStore()
const previewDevice = inject<StorefrontPreviewDevice | null>(STOREFRONT_PREVIEW_DEVICE, null)

const source = computed(() => setting<'upcoming' | 'manual'>(props.section.settings, 'source', 'upcoming'))
const limit = computed(() => setting<number>(props.section.settings, 'limit', 6))
const layout = computed(() => setting<'carousel' | 'grid'>(props.section.settings, 'layout', 'carousel'))
const ids = computed(() => setting<string[]>(props.section.settings, 'ids', []))

onMounted(() => catalog.load())

const items = computed(() => {
  if (source.value === 'manual') {
    const wanted = ids.value
    const picked = catalog.events.filter((e) => wanted.includes(e.slug ?? '') || wanted.includes(e.id))
    return picked.length ? picked : catalog.upcoming.slice(0, limit.value)
  }
  return catalog.upcoming.slice(0, limit.value)
})
</script>

<template>
  <div>
    <p v-if="catalog.loading" class="py-8 text-sm text-subtle">Загрузка подборки…</p>

    <div v-else-if="!items.length" class="surface-card px-4 py-6 text-sm text-subtle">
      Нет событий для подборки. Опубликуйте мероприятие или выберите их вручную в конструкторе.
    </div>

    <!-- Карусель: на телефоне один слайд во всю ширину, на планшете два, на десктопе три. -->
    <div
      v-else-if="layout === 'carousel'"
      class="featured-carousel -mx-4 flex snap-x snap-mandatory gap-4 overflow-x-auto px-4 pb-2 no-scrollbar sm:-mx-6 sm:px-6"
    >
      <div
        v-for="event in items"
        :key="event.id"
        class="featured-slide flex-none snap-start"
        :class="previewDevice === 'mobile' ? 'featured-slide--full' : ''"
      >
        <EventCard :event="event" />
      </div>
    </div>

    <div
      v-else
      class="featured-grid"
      :class="previewDevice ? `featured-grid--preview-${previewDevice}` : ''"
    >
      <EventCard v-for="event in items" :key="event.id" :event="event" />
    </div>
  </div>
</template>

<style scoped>
.featured-slide {
  width: 86%;
}

@media (min-width: 601px) {
  .featured-slide {
    width: 46%;
  }
}

@media (min-width: 1024px) {
  .featured-slide {
    width: 31%;
  }
}

.featured-slide.featured-slide--full {
  width: 100%;
}

.featured-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-items: stretch;
  gap: 12px;
}

@media (min-width: 601px) {
  .featured-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
  }
}

@media (min-width: 1024px) {
  .featured-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
  }
}

.featured-grid--preview-mobile {
  grid-template-columns: minmax(0, 1fr);
}

.featured-grid--preview-desktop {
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
}
</style>
