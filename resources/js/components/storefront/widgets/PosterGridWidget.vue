<script setup lang="ts">
/**
 * Афиша — главный виджет витрины.
 *
 * Что настраивается: раскладка (сетка/список), число колонок, лимит,
 * сортировка, фильтр по категории и показ чипсов фильтров. Плюс виджет
 * слушает ?q= — чипсы «Категории» выше ведут сюда же, поэтому фильтр
 * работает как навигация, а не как локальное состояние одной секции.
 *
 * Карточка отвечает на вопрос «что, где, когда и почём» без перехода:
 * цена и дата видны сразу (первый экран — не каталог для чтения, а витрина).
 */
import { computed, inject, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import EventCard from '@/components/storefront/EventCard.vue'
import NEmptyState from '@/components/ui/NEmptyState.vue'
import { useCatalogStore } from '@/stores/catalog'
import { money, dateFull, time } from '@/lib/format'
import { setting, type MobileLayout } from '@/lib/storefront'
import type { StorefrontSection } from '@/lib/storefront'
import {
  STOREFRONT_PREVIEW_DEVICE,
  type StorefrontPreviewDevice,
} from '@/lib/storefrontPreview'

const props = defineProps<{ section: StorefrontSection }>()

const catalog = useCatalogStore()
const route = useRoute()
const router = useRouter()
const previewDevice = inject<StorefrontPreviewDevice | null>(STOREFRONT_PREVIEW_DEVICE, null)

const layout = computed(() => setting<'grid' | 'list'>(props.section.settings, 'layout', 'grid'))
const columns = computed(() => setting<number>(props.section.settings, 'columns', 3))
const limit = computed(() => setting<number>(props.section.settings, 'limit', 12))
const mobileLayout = computed<MobileLayout>(() => {
  const value = setting<string>(props.section.settings, 'mobileLayout', 'horizontal')
  return value === 'vertical' || value === 'compact' ? value : 'horizontal'
})
const sort = computed(() => setting<'date' | 'price' | 'title'>(props.section.settings, 'sort', 'date'))
const fixedCategory = computed(() => setting<string>(props.section.settings, 'category', ''))
const showFilters = computed(() => setting<boolean>(props.section.settings, 'showFilters', true))

/** Категория из адреса: её выставляет виджет «Категории». */
const queryCategory = computed(() => String(route.query.cat ?? route.query.q ?? ''))
const activeCategory = ref('')

watch(
  queryCategory,
  (value) => {
    activeCategory.value = value || fixedCategory.value
  },
  { immediate: true },
)

watch(fixedCategory, (value) => {
  if (!queryCategory.value) activeCategory.value = value
})

onMounted(() => catalog.load())

const filtered = computed(() => {
  const q = String(route.query.q ?? '').toLowerCase()
  let list = catalog.events

  if (activeCategory.value) {
    list = list.filter((e) => catalog.categoryName(e) === activeCategory.value)
  }
  if (q) {
    list = list.filter(
      (e) =>
        (e.title ?? '').toLowerCase().includes(q) ||
        catalog.venueName(e).toLowerCase().includes(q) ||
        catalog.venueCity(e).toLowerCase().includes(q),
    )
  }

  const sorted = [...list]
  if (sort.value === 'date') sorted.sort((a, b) => catalog.startsAt(a) - catalog.startsAt(b))
  if (sort.value === 'price') sorted.sort((a, b) => catalog.priceFrom(a) - catalog.priceFrom(b))
  if (sort.value === 'title') sorted.sort((a, b) => (a.title ?? '').localeCompare(b.title ?? '', 'ru'))

  return sorted.slice(0, limit.value)
})

const chips = computed(() => {
  const own = catalog.categories
  const base = activeCategory.value && !own.includes(activeCategory.value) ? [activeCategory.value] : []
  return ['Все', ...base, ...own]
})

function pickCategory(name: string): void {
  activeCategory.value = name === 'Все' ? '' : name
  // Чип — это навигация: состояние фильтра должно выжить при «назад».
  router.push({ path: '/', query: name === 'Все' ? {} : { cat: name } })
}

function openEvent(slug: string | undefined, id: string): void {
  router.push(`/event/${slug || id}`)
}

function sessionStartsAt(event: { sessions?: Array<{ startsAt?: string; starts_at?: string }> }): string {
  return event.sessions?.[0]?.startsAt ?? event.sessions?.[0]?.starts_at ?? ''
}

function eventTimeZone(event: { timezone?: string | null; sessions?: Array<{ timezone?: string | null }> }): string | undefined {
  return event.timezone ?? event.sessions?.[0]?.timezone ?? undefined
}
</script>

<template>
  <div>
    <!-- Фильтры: сегменты, а не выпадающий список — выбрать одним касанием -->
    <div v-if="showFilters && chips.length > 2" class="mb-5 overflow-x-auto pb-1 no-scrollbar">
      <div class="flex gap-2">
        <button
          v-for="chip in chips"
          :key="chip"
          type="button"
          :class="[
            'flex-none rounded-full border px-3.5 py-1.5 text-sm transition-colors duration-120',
            (chip === 'Все' ? !activeCategory : activeCategory === chip)
              ? 'border-brand-500 bg-brand-500/12 text-brand-300'
              : 'border-line bg-surface text-muted hover:border-brand-500/40 hover:text-content',
          ]"
          @click="pickCategory(chip)"
        >
          {{ chip }}
        </button>
      </div>
    </div>

    <p v-if="catalog.loading" class="py-8 text-sm text-subtle">Загрузка афиши…</p>

    <div v-else-if="catalog.error" class="surface-card px-4 py-6 text-sm text-rose-400">
      Не удалось загрузить мероприятия: {{ catalog.error }}
    </div>

    <!-- Сетка -->
    <div
      v-else-if="filtered.length && layout === 'grid'"
      class="event-grid"
      :class="previewDevice ? `event-grid--preview-${previewDevice}` : ''"
      :data-columns="columns"
      :data-mobile-layout="mobileLayout"
    >
      <EventCard
        v-for="event in filtered"
        :key="event.id"
        :event="event"
        :mobile-layout="mobileLayout"
      />
    </div>

    <!-- Список: плотнее, удобнее для десятка событий одного формата -->
    <ul v-else-if="filtered.length" class="divide-y divide-line overflow-hidden rounded-xl border border-line bg-surface">
      <li v-for="event in filtered" :key="event.id">
        <button
          type="button"
          class="flex w-full items-center gap-4 p-3.5 text-left transition-colors hover:bg-surface-2"
          @click="openEvent(event.slug, event.id)"
        >
          <span
            class="h-16 w-16 flex-none rounded-lg bg-cover bg-center"
            :class="event.poster ? '' : 'bg-surface-3'"
            :style="event.poster ? { backgroundImage: `url(${event.poster})` } : undefined"
            aria-hidden="true"
          />
          <span class="min-w-0 flex-1">
            <span class="block break-words font-storefront-display text-[1rem] font-bold leading-snug text-content sm:text-[1.125rem]">{{ event.title }}</span>
            <span class="mt-0.5 block truncate text-[0.8125rem] text-muted sm:text-[0.875rem]">
              {{ catalog.venueName(event) }}<template v-if="catalog.venueCity(event)"> · {{ catalog.venueCity(event) }}</template>
            </span>
            <span v-if="sessionStartsAt(event)" class="mt-0.5 block text-[0.8125rem] text-muted sm:text-[0.875rem]">
              {{ dateFull(sessionStartsAt(event), eventTimeZone(event)) }} · {{ time(sessionStartsAt(event), eventTimeZone(event)) }}
            </span>
          </span>
          <span class="flex-none text-right">
            <span class="block text-2xs uppercase tracking-wide text-subtle">от</span>
            <span class="block text-[1.0625rem] font-bold tabular-nums text-content">{{ money(catalog.priceFrom(event)) }}</span>
          </span>
        </button>
      </li>
    </ul>

    <NEmptyState
      v-else
      class="surface-card"
      icon="⌕"
      title="В афише пока пусто"
      description="Опубликуйте мероприятие в админке — оно сразу появится в афише."
      action-label="Сбросить фильтр"
      @action="pickCategory('Все')"
    />
  </div>
</template>

<style scoped>
/*
 * Сетка афиши.
 *
 *   0–600 px      — одна колонка (по умолчанию горизонтальная карточка);
 *                   настройка mobileLayout может включить вертикальную или 2×N;
 *   601–1023 px   — две колонки;
 *   от 1024 px    — 2, 3 или 4 колонки из конструктора.
 *
 * `minmax(0, 1fr)` обязателен: иначе длинное слово в названии распирает
 * колонку и появляется горизонтальная прокрутка. Предпросмотр в конструкторе
 * задаёт устройство классом: медиазапросы смотрят на окно админки, а не на
 * рамку предпросмотра.
 */
.event-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-items: stretch;
  gap: 12px;
  min-width: 0;
}

@media (min-width: 601px) {
  .event-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
  }
}

@media (min-width: 1024px) {
  .event-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
  }

  .event-grid[data-columns='2'] {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .event-grid[data-columns='4'] {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .event-grid[data-mobile-layout='compact'] {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
  }
}

.event-grid--preview-mobile {
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
}

.event-grid--preview-mobile[data-mobile-layout='compact'] {
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.event-grid--preview-desktop {
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
}

.event-grid--preview-desktop[data-columns='2'] {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.event-grid--preview-desktop[data-columns='4'] {
  grid-template-columns: repeat(4, minmax(0, 1fr));
}
</style>
