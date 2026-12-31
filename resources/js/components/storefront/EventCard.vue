<script setup lang="ts">
/**
 * Карточка мероприятия публичной витрины.
 *
 * Две раскладки:
 *   • до 600 px — горизонтальная: афиша 2:3 слева, информация и действие справа;
 *     организатор может переключить её на вертикальную или компактную сетку 2×N;
 *   • от 601 px — крупная афиша сверху, информация снизу; в ряду карточки одной
 *     высоты, цена и кнопка всегда стоят на одном месте.
 *
 * Афиша — главный визуальный элемент. Дата, цена, статус и избранное вынесены
 * с изображения в информационную часть: они не перекрывают лица и логотипы на
 * постере и остаются читаемыми на светлых и тёмных афишах. Статус — ровно один,
 * из `lib/eventSales` (серверный `sales_status`), без второй плашки события.
 */
import { computed, inject, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { dateFull, money, time } from '@/lib/format'
import { isCustomerSession } from '@/lib/customer'
import { useLoyaltyStore } from '@/stores/loyalty'
import {
  salesPresentation,
  salesSession,
  sessionStartsAt,
} from '@/lib/eventSales'
import {
  STOREFRONT_PREVIEW_DEVICE,
  type StorefrontPreviewDevice,
} from '@/lib/storefrontPreview'
import type { EventCard as EventCardType } from '@/lib/types'
import type { MobileLayout } from '@/lib/storefront'

const props = withDefaults(
  defineProps<{
    event: EventCardType
    /** Представление на телефоне (≤ 600 px). На планшете и десктопе не влияет. */
    mobileLayout?: MobileLayout
  }>(),
  { mobileLayout: 'horizontal' },
)

const router = useRouter()
const route = useRoute()
const loyalty = useLoyaltyStore()
const previewDevice = inject<StorefrontPreviewDevice | null>(STOREFRONT_PREVIEW_DEVICE, null)

const presentation = computed(() => salesPresentation(props.event))

/** Сеанс, по которому сервер посчитал статус: его дату и показываем. */
const nextSession = computed(() => salesSession(props.event))

const eventUrl = computed(() => `/event/${props.event.slug || props.event.id}`)

const posterSrc = computed(() => {
  const source = props.event.poster ?? ''
  return source.trim()
})

/**
 * URL афиши может быть задан, но не открываться (файл удалён, CDN ответил
 * ошибкой). Пустой прямоугольник вместо афиши выглядит как сломанная карточка,
 * поэтому при ошибке загрузки показываем ту же нейтральную заглушку, что и для
 * мероприятия без изображения. При смене URL (перерендер/другой event) ошибка
 * сбрасывается, чтобы новая афиша получила шанс загрузиться.
 */
const imageFailed = ref(false)
const imageLoaded = ref(false)
watch(posterSrc, () => {
  imageFailed.value = false
  imageLoaded.value = false
})
const showPoster = computed(() => posterSrc.value !== '' && !imageFailed.value)

const priceFromMinor = computed<number | null>(() => {
  const raw = props.event.price_from_minor ?? props.event.priceFromMinor
  return typeof raw === 'number' && raw >= 0 ? raw : null
})

/**
 * Цена — всегда в нижнем блоке, а не поверх афиши. `null` — «неизвестно»,
 * а не «бесплатно»; ноль — честное «Бесплатно».
 */
const priceLabel = computed(() => {
  if (priceFromMinor.value === null) return 'Цена не указана'
  if (priceFromMinor.value === 0) return 'Бесплатно'
  return `от ${money(priceFromMinor.value)}`
})

const ageLabel = computed(() => {
  const raw = props.event.age_limit
  if (raw === null || raw === undefined || raw === '') return ''
  const text = String(raw).trim()
  return /^\d+$/.test(text) ? `${text}+` : text
})

const categoryName = computed(() =>
  typeof props.event.category === 'string'
    ? props.event.category
    : (props.event.category?.name ?? ''),
)

const venueLabel = computed(() => {
  const venue = props.event.venue
  const name = typeof venue === 'string' ? venue : (venue?.name ?? props.event.city ?? '')
  const city = typeof venue === 'string' ? '' : (venue?.city ?? '')
  if (!name) return city
  if (!city || name.toLowerCase().includes(city.toLowerCase())) return name
  return `${name}, ${city}`
})

const startsAt = computed(() => sessionStartsAt(nextSession.value))
const timezone = computed(
  () => nextSession.value?.timezone ?? props.event.timezone ?? undefined,
)
const dateLabel = computed(() => (startsAt.value ? dateFull(startsAt.value, timezone.value) : ''))
const timeLabel = computed(() => (startsAt.value ? time(startsAt.value, timezone.value) : ''))

const favoriteOn = computed(() => {
  const eventId = props.event.public_id ?? ''
  return eventId !== '' && loyalty.isFavorite(eventId)
})

async function onFavorite(): Promise<void> {
  const eventId = props.event.public_id ?? ''
  if (eventId === '') return

  // Гость не хранит избранное на сервере: отправляем войти и возвращаем на карточку.
  if (!isCustomerSession()) {
    void router.push({ path: '/login', query: { redirect: route.fullPath } })
    return
  }

  try {
    await loyalty.toggleFavorite(eventId)
  } catch {
    /* состояние меняет только ответ сервера — при ошибке сердце остаётся прежним */
  }
}
</script>

<template>
  <article
    class="event-card group font-storefront"
    :class="[
      `event-card--${mobileLayout}`,
      previewDevice ? `event-card--preview-${previewDevice}` : '',
    ]"
    :data-mobile-layout="mobileLayout"
    :data-sales-status="presentation.status"
    :data-event-id="event.id"
  >
    <!-- Афиша: только изображение или нейтральная заглушка. Никаких дат, цен,
         градиентов и плашек поверх постера. -->
    <div class="event-card__media">
      <img
        v-if="showPoster"
        :src="posterSrc"
        :alt="event.title ? `${event.title} — афиша` : 'Афиша'"
        class="event-card__image"
        loading="lazy"
        decoding="async"
        @load="imageLoaded = true"
        @error="imageFailed = true"
      >
      <!-- Заглушка видна, пока афиша грузится, и остаётся, если её нет или
           ссылка битая. После успешной загрузки изображение её закрывает. -->
      <div
        v-show="!showPoster || !imageLoaded"
        class="event-card__placeholder"
        role="img"
        aria-label="Афиша отсутствует"
      >
        <svg viewBox="0 0 48 48" fill="none" aria-hidden="true">
          <rect x="9" y="7" width="30" height="34" rx="4" stroke="currentColor" stroke-width="1.6" />
          <path d="M15 18h18M15 24h18M15 30h10" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
        </svg>
      </div>
    </div>

    <div class="event-card__body">
      <div class="event-card__head">
        <div class="event-card__meta">
          <span v-if="categoryName" class="event-card__category">{{ categoryName }}</span>
          <span v-if="ageLabel" class="event-card__age" :aria-label="`Возрастное ограничение ${ageLabel}`">{{ ageLabel }}</span>
        </div>

        <!-- Избранное — в информационной части, а не поверх афиши. -->
        <button
          v-if="event.public_id"
          type="button"
          class="event-card__favorite"
          :class="favoriteOn ? 'is-on' : ''"
          :aria-label="favoriteOn ? 'Убрать из избранного' : 'Добавить в избранное'"
          :aria-pressed="favoriteOn"
          @click="onFavorite"
        >
          <svg viewBox="0 0 24 24" aria-hidden="true">
            <path
              d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78Z"
              :fill="favoriteOn ? 'currentColor' : 'none'"
              stroke="currentColor"
              stroke-width="1.8"
              stroke-linecap="round"
              stroke-linejoin="round"
            />
          </svg>
          <!-- Символ сохранён для прежних тестов/скринридеров: визуально
               сердце рисует SVG, а этот текст скрыт от глаз и доступного дерева. -->
          <span class="sr-only" aria-hidden="true">{{ favoriteOn ? '♥' : '♡' }}</span>
        </button>
      </div>

      <h3 class="event-card__title font-storefront-display">{{ event.title }}</h3>

      <div class="event-card__details">
        <p v-if="dateLabel" class="event-card__when">
          <span>{{ dateLabel }}</span>
          <span v-if="timeLabel" class="event-card__time">{{ timeLabel }}</span>
        </p>
        <p v-if="venueLabel" class="event-card__venue">{{ venueLabel }}</p>
      </div>

      <div class="event-card__footer">
        <p class="event-card__status" :class="presentation.toneClass" :data-sales-status="presentation.status">
          <span class="event-card__status-dot" aria-hidden="true" />
          {{ presentation.label }}
        </p>

        <div class="event-card__purchase">
          <span class="event-card__price">{{ priceLabel }}</span>
          <RouterLink
            :to="eventUrl"
            class="event-card__cta"
            :class="presentation.buttonClass"
            :data-action="presentation.canPurchase ? 'buy' : 'details'"
          >
            {{ presentation.ctaLabel }}
          </RouterLink>
        </div>
      </div>
    </div>

    <!-- Вся карточка кликабельна; кнопка и избранное лежат выше по z-index.
         Доступное имя «Открыть событие …» сохранено: по нему карточку находят
         сценарии покупки, органайзера и скринридеры. Ссылка не вложена в
         ссылку и не является кнопкой. -->
    <RouterLink
      :to="eventUrl"
      class="event-card__overlay"
      :aria-label="`Открыть событие ${event.title}`"
    />
  </article>
</template>

<style scoped>
.event-card {
  --card-pad: 14px;
  --card-title-size: 1.1875rem;
  --card-meta-size: 0.875rem;
  --card-price-size: 1.125rem;
  --card-cta-size: 0.875rem;
  --card-radius: clamp(12px, var(--radius), 16px);
  position: relative;
  display: flex;
  flex-direction: column;
  width: 100%;
  min-width: 0;
  height: 100%;
  overflow: hidden;
  border: 1px solid rgb(var(--line));
  border-radius: var(--card-radius);
  background: rgb(var(--surface));
  box-shadow: 0 1px 2px rgb(11 9 24 / 0.05);
  transition:
    transform 180ms cubic-bezier(0.22, 1, 0.36, 1),
    box-shadow 180ms ease-out,
    border-color 180ms ease-out;
}

.event-card__media {
  position: relative;
  flex: none;
  width: 100%;
  aspect-ratio: 2 / 3;
  overflow: hidden;
  background: rgb(var(--surface-2));
}

.event-card__image {
  position: relative;
  z-index: 1;
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
  transition: transform 420ms cubic-bezier(0.22, 1, 0.36, 1);
}

.event-card__placeholder {
  position: absolute;
  z-index: 0;
  inset: 0;
  display: grid;
  place-items: center;
  width: 100%;
  height: 100%;
  color: rgb(var(--content-subtle) / 0.7);
  background: rgb(var(--surface-2));
}

.event-card__placeholder svg {
  width: clamp(40px, 28%, 72px);
  height: auto;
  opacity: 0.75;
}

.event-card__body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
  padding: 12px var(--card-pad) var(--card-pad);
}

.event-card__head {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  min-width: 0;
}

.event-card__meta {
  display: flex;
  flex: 1 1 auto;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 8px;
  min-width: 0;
  min-height: 44px;
  align-content: center;
}

.event-card__category {
  min-width: 0;
  color: rgb(var(--brand-600));
  font-size: 0.6875rem;
  font-weight: 700;
  line-height: 1.35;
  letter-spacing: 0.09em;
  text-transform: uppercase;
  overflow-wrap: anywhere;
}

:global(.dark) .event-card__category {
  color: rgb(var(--brand-300));
}

.event-card__age {
  display: inline-flex;
  flex: none;
  align-items: center;
  min-height: 20px;
  padding: 0 6px;
  border-radius: 6px;
  background: rgb(var(--surface-3));
  color: rgb(var(--content-muted));
  font-size: 11px;
  font-weight: 600;
  line-height: 1;
  letter-spacing: 0.01em;
  white-space: nowrap;
}

.event-card__favorite {
  z-index: 20;
  display: grid;
  flex: none;
  place-items: center;
  width: 44px;
  height: 44px;
  margin: -10px -10px 0 0;
  border: 0;
  border-radius: 999px;
  background: transparent;
  color: rgb(var(--content-subtle));
  transition: color 150ms ease, background-color 150ms ease, transform 150ms ease;
}

.event-card__favorite svg {
  width: 20px;
  height: 20px;
}

.event-card__favorite:hover {
  background: rgb(var(--surface-2));
  color: rgb(var(--content));
}

.event-card__favorite:active {
  transform: scale(0.94);
}

.event-card__favorite.is-on {
  color: #e11d48;
}

.event-card__favorite:focus-visible {
  outline: 2px solid rgb(var(--brand-400));
  outline-offset: -4px;
}

.event-card__title {
  display: -webkit-box;
  overflow: hidden;
  margin: 0;
  color: rgb(var(--content));
  font-size: var(--card-title-size);
  font-weight: 700;
  line-height: 1.3;
  letter-spacing: -0.015em;
  text-wrap: pretty;
  overflow-wrap: anywhere;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 3;
  line-clamp: 3;
}

.event-card__details {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.event-card__when {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 2px 7px;
  margin: 0;
  color: rgb(var(--content-muted));
  font-size: var(--card-meta-size);
  line-height: 1.45;
  overflow-wrap: anywhere;
}

.event-card__time {
  color: rgb(var(--content));
  font-size: var(--card-meta-size);
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.event-card__venue {
  margin: 0;
  color: rgb(var(--content-muted));
  font-size: var(--card-meta-size);
  line-height: 1.45;
  overflow-wrap: anywhere;
}

.event-card__footer {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
  margin-top: auto;
  padding-top: 6px;
}

.event-card__status {
  display: inline-flex;
  align-items: flex-start;
  gap: 6px;
  margin: 0;
  font-size: 0.75rem;
  font-weight: 600;
  line-height: 1.4;
  letter-spacing: 0.015em;
  overflow-wrap: anywhere;
}

.event-card__status-dot {
  flex: none;
  width: 6px;
  height: 6px;
  margin-top: 4px;
  border-radius: 999px;
  background: currentColor;
}

.event-card__purchase {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 10px;
  min-width: 0;
}

.event-card__price {
  color: rgb(var(--content));
  font-size: var(--card-price-size);
  font-weight: 700;
  line-height: 1.3;
  letter-spacing: -0.01em;
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}

.event-card__cta {
  position: relative;
  z-index: 10;
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  min-height: 44px;
  padding: 0 14px;
  border-radius: 10px;
  font-size: var(--card-cta-size);
  font-weight: 700;
  line-height: 1.25;
  letter-spacing: -0.005em;
  text-align: center;
  text-decoration: none;
  white-space: nowrap;
  transition: background-color 150ms ease, color 150ms ease, box-shadow 150ms ease;
}

.event-card__cta:hover {
  box-shadow: 0 8px 18px -12px rgb(var(--brand-500) / 0.55);
}

.event-card__cta:focus-visible {
  outline: 2px solid rgb(var(--brand-300));
  outline-offset: 2px;
}

.event-card__overlay {
  position: absolute;
  z-index: 1;
  inset: 0;
  border-radius: inherit;
}

.event-card__overlay:focus-visible {
  outline: 2px solid rgb(var(--brand-400));
  outline-offset: -3px;
}

/* ── Наведение: только тень, цвет и лёгкий подъём — без изменения размеров. ── */
@media (hover: hover) {
  .event-card:hover {
    transform: translateY(-3px);
    border-color: rgb(var(--line-strong));
    box-shadow: 0 18px 38px -22px rgb(11 9 24 / 0.38);
  }

  .event-card:hover .event-card__image {
    transform: scale(1.025);
  }
}

/* ── Планшет и десктоп: вертикальная карточка, афиша сверху. ─────────────── */
.event-card__purchase {
  flex-direction: row;
}

/* ── До 600 px: представление из настроек витрины. ───────────────────────── */
@media (max-width: 600px) {
  .event-card:not(.event-card--preview-desktop) {
    --card-pad: 12px;
    --card-title-size: 1.0625rem;
    --card-meta-size: 0.8125rem;
    --card-price-size: 1.0625rem;
    --card-cta-size: 0.8125rem;
  }

  /* Горизонтальная — по умолчанию. */
  .event-card--horizontal:not(.event-card--preview-desktop) {
    flex-direction: row;
    align-items: flex-start;
    gap: 12px;
    padding: 12px;
  }

  .event-card--horizontal:not(.event-card--preview-desktop) .event-card__media {
    flex: 0 0 clamp(96px, 30%, 124px);
    width: auto;
    align-self: flex-start;
    border-radius: calc(var(--card-radius) - 4px);
  }

  .event-card--horizontal:not(.event-card--preview-desktop) .event-card__body {
    flex: 1 1 auto;
    gap: 7px;
    padding: 0;
  }

  .event-card--horizontal:not(.event-card--preview-desktop) .event-card__purchase {
    flex-direction: column;
    align-items: stretch;
    gap: 8px;
  }

  .event-card--horizontal:not(.event-card--preview-desktop) .event-card__cta {
    width: 100%;
  }

  /* Вертикальная — одна в ряд; отступы и типографика чуть плотнее десктопа. */
  .event-card--vertical:not(.event-card--preview-desktop) .event-card__body {
    padding: 12px;
  }

  /* Компактная сетка — две в ряд. Карточка вертикальная и предельно плотная. */
  .event-card--compact:not(.event-card--preview-desktop) {
    --card-pad: 12px;
    border-radius: 14px;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__body {
    gap: 6px;
    padding: 12px;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__meta {
    gap: 3px 5px;
    min-height: 44px;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__favorite {
    width: 44px;
    height: 44px;
    margin: -9px -8px 0 0;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__category {
    font-size: 0.625rem;
    letter-spacing: 0.06em;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__age {
    min-height: 18px;
    padding: 0 4px;
    font-size: 10px;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__title {
    font-size: 0.875rem;
    line-height: 1.3;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__when,
  .event-card--compact:not(.event-card--preview-desktop) .event-card__venue {
    font-size: 0.75rem;
    line-height: 1.4;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__time {
    font-size: 0.75rem;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__status {
    font-size: 0.6875rem;
    gap: 5px;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__price {
    font-size: 0.875rem;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__purchase {
    flex-direction: column;
    align-items: stretch;
    gap: 6px;
  }

  .event-card--compact:not(.event-card--preview-desktop) .event-card__cta {
    width: 100%;
    padding: 0 8px;
    font-size: 12px;
  }
}

/* ── Принудительный мобильный предпросмотр в конструкторе. ──────────────── */
.event-card--preview-mobile {
  --card-pad: 12px;
  --card-title-size: 1.0625rem;
  --card-meta-size: 0.8125rem;
  --card-price-size: 1.0625rem;
  --card-cta-size: 0.8125rem;
}

.event-card--preview-mobile.event-card--horizontal {
  flex-direction: row;
  align-items: flex-start;
  gap: 12px;
  padding: 12px;
}

.event-card--preview-mobile.event-card--horizontal .event-card__media {
  flex: 0 0 clamp(96px, 30%, 124px);
  width: auto;
  align-self: flex-start;
  border-radius: calc(var(--card-radius) - 4px);
}

.event-card--preview-mobile.event-card--horizontal .event-card__body {
  flex: 1 1 auto;
  gap: 7px;
  padding: 0;
}

.event-card--preview-mobile.event-card--horizontal .event-card__purchase {
  flex-direction: column;
  align-items: stretch;
  gap: 8px;
}

.event-card--preview-mobile.event-card--horizontal .event-card__cta {
  width: 100%;
}

.event-card--preview-mobile.event-card--vertical .event-card__body {
  padding: 12px;
}

.event-card--preview-mobile.event-card--compact {
  --card-pad: 12px;
  border-radius: 14px;
}

.event-card--preview-mobile.event-card--compact .event-card__body {
  gap: 6px;
  padding: 12px;
}

.event-card--preview-mobile.event-card--compact .event-card__meta {
  gap: 3px 5px;
  min-height: 44px;
}

.event-card--preview-mobile.event-card--compact .event-card__favorite {
  width: 44px;
  height: 44px;
  margin: -9px -8px 0 0;
}

.event-card--preview-mobile.event-card--compact .event-card__category {
  font-size: 0.625rem;
  letter-spacing: 0.06em;
}

.event-card--preview-mobile.event-card--compact .event-card__age {
  min-height: 18px;
  padding: 0 4px;
  font-size: 10px;
}

.event-card--preview-mobile.event-card--compact .event-card__title {
  font-size: 0.875rem;
  line-height: 1.3;
}

.event-card--preview-mobile.event-card--compact .event-card__when,
.event-card--preview-mobile.event-card--compact .event-card__venue {
  font-size: 0.75rem;
  line-height: 1.4;
}

.event-card--preview-mobile.event-card--compact .event-card__time {
  font-size: 0.75rem;
}

.event-card--preview-mobile.event-card--compact .event-card__status {
  font-size: 0.6875rem;
  gap: 5px;
}

.event-card--preview-mobile.event-card--compact .event-card__price {
  font-size: 0.875rem;
}

.event-card--preview-mobile.event-card--compact .event-card__purchase {
  flex-direction: column;
  align-items: stretch;
  gap: 6px;
}

.event-card--preview-mobile.event-card--compact .event-card__cta {
  width: 100%;
  padding: 0 8px;
  font-size: 12px;
}

/* Десктопный предпросмотр живёт внутри админки: он не должен сжиматься
   админскими медиазапросами, даже если окно конструктора узкое. */
.event-card--preview-desktop {
  --card-pad: 14px;
  flex-direction: column;
  align-items: stretch;
  gap: 0;
  padding: 0;
}

.event-card--preview-desktop .event-card__media {
  flex: none;
  width: 100%;
  border-radius: 0;
}

.event-card--preview-desktop .event-card__body {
  padding: 12px var(--card-pad) var(--card-pad);
}

.event-card--preview-desktop .event-card__purchase {
  flex-direction: row;
  align-items: center;
}

.event-card--preview-desktop .event-card__cta {
  width: auto;
  padding: 0 14px;
  font-size: var(--card-cta-size);
}
</style>
