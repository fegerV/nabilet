<script setup lang="ts">
/**
 * Оболочка витрины.
 *
 * Шапка прилипает, потому что корзина и счётчик выбранных мест должны быть
 * доступны в любой точке страницы — пользователь не должен скроллить наверх,
 * чтобы понять, сколько уже выбрал. На мобильном навигация сворачивается в
 * нижнюю панель: до низа экрана дотянуться легче, чем до верха.
 *
 * Логотип, имя, меню, подвал и видимость поиска/корзины берутся из конфига
 * витрины: площадка настраивает брендинг в админке, а не в коде.
 */
import { computed, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useUiStore } from '@/stores/ui'
import { useCartStore } from '@/stores/cart'
import { useStorefrontStore } from '@/stores/storefront'
import { customerUser, isCustomerSession } from '@/lib/customer'
import { useLoyaltyStore } from '@/stores/loyalty'
import { installEmbedHeightReporter, isInsideIframe, postEmbedEvent } from '@/lib/embed-bridge'

const ui = useUiStore()
const cart = useCartStore()
const storefront = useStorefrontStore()
const router = useRouter()
const route = useRoute()

const search = ref('')
const cartCount = computed(() => cart.ticketsCount)

/*
 * Кнопка кабинета. Состояние сессии читается из localStorage, поэтому обновляем
 * его на каждой навигации: вход, регистрация, выход и смена пароля — всё это
 * переходы, а подписки на `storage` не хватило бы (событие не срабатывает в том
 * же документе, который его вызвал).
 */
const account = ref({ authed: false, label: '' })

/**
 * «Клуб зрителей»: отметки «♡»/«🔔» на витрине и чип бонусного счёта.
 *
 * Грузятся здесь, а не в компонентах: сердце на карточке афиши и кнопка на
 * странице события спрашивают одно и то же состояние, и десять карточек не
 * должны делать десять запросов к `/me/favorites`. Баланс — там же: чип в
 * шапке и плитка в кабинете показывают одно число. `load()` сам не ходит в
 * сеть без аккаунта и не повторяется при навигации.
 *
 * Выход гасит и отметки, и баланс: иначе после смены аккаунта в том же
 * браузере чужой список ещё мигал бы «♥», а в шапке висел бы чужой счёт.
 */
const loyalty = useLoyaltyStore()

function refreshAccount(): void {
  const authed = isCustomerSession()
  const user = customerUser()
  const name = [user?.first_name, user?.last_name].filter(Boolean).join(' ').trim()

  account.value = { authed, label: name || user?.email || '' }

  if (authed) void loyalty.load()
  else loyalty.reset()
}

watch(() => route.fullPath, refreshAccount, { immediate: true })

const branding = computed(() => storefront.config.branding)
const header = computed(() => storefront.config.header)
const footer = computed(() => storefront.config.footer)

/* Иконка пункта меню: конфиг хранит подпись и путь, glyph подбираем по пути,
 * чтобы организатор не вводил «▦» руками. */
const ICONS: Record<string, string> = {
  '/': '▦',
  '/calendar': '◷',
  '/venues': '⌂',
  '/promos': '★',
  '/tickets': '◫',
  '/admin': '◈',
}

const nav = computed(() => {
  const configured = header.value.nav ?? []
  if (!configured.length) return [{ label: 'Афиша', to: '/', icon: '▦', external: false }]
  return configured.map((item) => {
    const to = item.to ?? item.url ?? '/'
    return {
      label: item.label,
      to,
      icon: ICONS[to] ?? (to.startsWith('/?') ? '▤' : '◇'),
      // CMS-страницы и внешние адреса — обычные <a>: в SPA нет /page/:slug.
      external: to.startsWith('/page/') || /^https?:\/\//.test(to),
    }
  })
})

const mobileMenuOpen = ref(false)
watch(() => route.fullPath, () => { mobileMenuOpen.value = false })

function submitSearch(): void {
  if (search.value.trim()) router.push({ path: '/', query: { q: search.value.trim() } })
}

/**
 * Тема по умолчанию приходит из настроек витрины («авто»/светлая/тёмная).
 * Выбор самого пользователя важнее: если он уже переключал тему, не перебиваем.
 */
watch(
  () => storefront.config.theme.mode,
  (mode) => {
    if (mode === 'auto') return
    const stored = localStorage.getItem('nabilet.theme')
    if (!stored) ui.setTheme(mode)
  },
  { immediate: true },
)

/*
 * Мост embed-виджета (ТЗ §48–51). Внутри чужого <iframe> родительская страница
 * должна узнавать о корзине (счётчик «в корзине N билетов» у хозяина сайта) и
 * подгонять высоту рамки. На обычной витрине (`window === parent`) код моста
 * исполнится впустую: ни одного postMessage не уйдёт.
 */
const cartStore = useCartStore()
let stopCartMirror: (() => void) | null = null
let stopHeightReporter: (() => void) | null = null

if (isInsideIframe()) {
  stopCartMirror = watch(
    () => [cartStore.count, cartStore.totalMinor] as const,
    ([count, totalMinor]) => {
      postEmbedEvent('cart', { count, total_minor: totalMinor })
    },
    { immediate: true },
  )

  stopHeightReporter = installEmbedHeightReporter()

  onUnmounted(() => {
    stopCartMirror?.()
    stopHeightReporter?.()
  })
}
</script>

<template>
  <div class="flex min-h-dvh flex-col bg-canvas font-storefront">
    <header class="glass sticky top-0 z-40 border-b border-line">
      <div class="mx-auto flex h-16 max-w-content items-center gap-3 px-4 sm:gap-5 sm:px-6">
        <!-- Логотип: картинка площадки или литера из бренд-градиента -->
        <RouterLink to="/" class="flex flex-none items-center gap-2.5">
          <img
            v-if="branding.logoUrl"
            :src="branding.logoUrl"
            :alt="branding.name"
            class="h-9 w-auto max-w-[8rem] object-contain"
          />
          <span
            v-else
            class="grid h-9 w-9 place-items-center rounded-lg bg-brand-gradient text-base font-bold text-brand-on shadow-brand"
            aria-hidden="true"
          >{{ branding.logoMark || branding.name.slice(0, 1) }}</span>
          <span class="hidden font-storefront-display text-lg font-bold tracking-tight text-content sm:block">{{ branding.name }}</span>
        </RouterLink>

        <!-- Поиск: на витрине ищут событие, а не раздел -->
        <form v-if="header.showSearch" class="min-w-0 flex-1" role="search" @submit.prevent="submitSearch">
          <div class="relative">
            <span aria-hidden="true" class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-subtle">⌕</span>
            <input
              v-model="search"
              type="search"
              placeholder="Событие, площадка или город"
              aria-label="Поиск событий"
              class="h-11 w-full rounded-lg border border-line bg-surface-2 pl-9 pr-3 text-sm text-content placeholder:text-subtle focus:border-brand-400 focus:outline-none focus:ring-2 focus:ring-brand-500/20"
            />
          </div>
        </form>

        <nav class="hidden items-center gap-1 md:flex" aria-label="Основное меню">
          <template v-for="item in nav" :key="item.to">
            <a
              v-if="item.external"
              :href="item.to"
              class="rounded-md px-3 py-2 text-sm text-muted transition-colors hover:bg-surface-3 hover:text-content"
            >{{ item.label }}</a>
            <RouterLink
              v-else
              :to="item.to"
              class="rounded-md px-3 py-2 text-sm text-muted transition-colors hover:bg-surface-3 hover:text-content"
              active-class="text-content bg-surface-3"
            >{{ item.label }}</RouterLink>
          </template>
        </nav>

        <!--
          Кабинет. Подпись — имя покупателя, а не «Кабинет»: покупатель должен
          узнавать себя в шапке, иначе непонятно, под чьим аккаунтом он смотрит
          билеты. Без сессии кнопка ведёт на вход и подписана «Войти» — это
          единственная точка входа в кабинет с витрины.
        -->
        <RouterLink
          :to="account.authed ? '/account' : '/login'"
          class="flex h-9 flex-none items-center gap-1.5 rounded-lg border border-line px-2.5 text-sm text-muted transition-colors hover:text-content"
          :aria-label="account.authed ? 'Личный кабинет' : 'Войти'"
        >
          <span aria-hidden="true">☺</span>
          <span class="hidden max-w-[9rem] truncate sm:block">
            {{ account.authed ? (account.label || 'Кабинет') : 'Войти' }}
          </span>
        </RouterLink>

        <!--
          Бонусный счёт. Чип появляется ТОЛЬКО когда баланс реально загружен
          (`loyalty.bonus !== null`): «✦ 0» до ответа сервера читалось бы как
          «бонусов нет», а их может быть сколько угодно. На узких экранах скрыт
          — там шапка уже тесная, и баланс достаётся из кабинета в один тап.
        -->
        <RouterLink
          v-if="account.authed && loyalty.bonus"
          to="/bonus"
          class="hidden h-9 flex-none items-center gap-1.5 rounded-lg border border-line px-2.5 text-sm text-muted transition-colors hover:text-content sm:flex"
          aria-label="Бонусный счёт"
        >
          <span aria-hidden="true" class="text-brand-400">✦</span>
          <span class="tabular-nums">{{ loyalty.bonusesCount }}</span>
        </RouterLink>

        <!-- Тема -->
        <button
          v-if="header.showThemeToggle"
          type="button"
          class="grid h-9 w-9 flex-none place-items-center rounded-lg border border-line text-sm text-muted transition-colors hover:text-content"
          :aria-label="ui.isDark ? 'Включить светлую тему' : 'Включить тёмную тему'"
          @click="ui.toggleTheme()"
        >{{ ui.isDark ? '☾' : '☀' }}</button>

        <!-- Корзина -->
        <button
          v-if="header.showCart"
          type="button"
          class="relative grid h-9 w-9 flex-none place-items-center rounded-lg bg-brand-500 text-sm text-brand-on transition-colors hover:bg-brand-400"
          aria-label="Корзина"
          @click="router.push('/checkout')"
        >
          <span aria-hidden="true">◷</span>
          <span
            v-if="cartCount > 0"
            class="absolute -right-1 -top-1 grid h-5 min-w-5 place-items-center rounded-full bg-accent-500 px-1 text-2xs font-bold text-accent-on"
          >{{ cartCount }}</span>
        </button>

        <button
          type="button"
          class="grid h-9 w-9 flex-none place-items-center rounded-lg border border-line text-sm md:hidden"
          aria-label="Меню"
          :aria-expanded="mobileMenuOpen"
          @click="mobileMenuOpen = !mobileMenuOpen"
        >{{ mobileMenuOpen ? '✕' : '☰' }}</button>
      </div>

      <!-- Раскрывающееся мобильное меню: нижняя панель показывает только
           основные разделы, а полный список — здесь. -->
      <div v-if="mobileMenuOpen" class="border-t border-line bg-surface px-4 py-2 md:hidden">
        <template v-for="item in nav" :key="'m-' + item.to">
          <a
            v-if="item.external"
            :href="item.to"
            class="block rounded-md px-2 py-2.5 text-sm text-muted hover:bg-surface-3 hover:text-content"
          >{{ item.label }}</a>
          <RouterLink
            v-else
            :to="item.to"
            class="block rounded-md px-2 py-2.5 text-sm text-muted hover:bg-surface-3 hover:text-content"
          >{{ item.label }}</RouterLink>
        </template>
      </div>
    </header>

    <main class="flex-1 pb-24 md:pb-0">
      <router-view />
    </main>

    <!-- Нижняя навигация: мобильный стандарт, а не компромисс -->
    <nav
      class="glass fixed inset-x-0 bottom-0 z-40 flex border-t border-line pb-2 md:hidden"
      aria-label="Основная навигация"
    >
      <template v-for="item in nav.slice(0, 5)" :key="'b-' + item.to">
        <a
          v-if="item.external"
          :href="item.to"
          class="flex flex-1 flex-col items-center gap-0.5 py-2 text-2xs text-subtle transition-colors safe-bottom"
        >
          <span aria-hidden="true" class="text-lg leading-none">{{ item.icon }}</span>
          {{ item.label }}
        </a>
        <RouterLink
          v-else
          :to="item.to"
          class="flex flex-1 flex-col items-center gap-0.5 py-2 text-2xs text-subtle transition-colors safe-bottom"
          active-class="!text-brand-400"
        >
          <span aria-hidden="true" class="text-lg leading-none">{{ item.icon }}</span>
          {{ item.label }}
        </RouterLink>
      </template>
    </nav>

    <footer class="border-t border-line">
      <div class="mx-auto max-w-content px-6 py-8">
        <div class="flex flex-wrap gap-8 md:justify-between">
          <div class="min-w-[180px] flex-1">
            <p class="text-sm font-semibold text-content">{{ branding.name }}</p>
            <p class="mt-1 max-w-xs text-xs leading-relaxed text-subtle">{{ footer.text || branding.tagline }}</p>
          </div>
          <div v-for="column in footer.columns ?? []" :key="column.title" class="min-w-[150px]">
            <p class="text-xs font-semibold uppercase tracking-wide text-content">{{ column.title }}</p>
            <ul class="mt-2 space-y-1.5">
              <li v-for="link in column.links" :key="link.label">
                <a :href="link.url" class="text-xs text-subtle transition-colors hover:text-content">{{ link.label }}</a>
              </li>
            </ul>
          </div>
        </div>
        <div v-if="footer.links?.length || footer.social?.length" class="mt-6 flex flex-wrap gap-4 border-t border-line pt-4">
          <a
            v-for="link in [...(footer.links ?? []), ...(footer.social ?? [])]"
            :key="link.label"
            :href="link.url"
            class="text-xs text-subtle transition-colors hover:text-content"
          >{{ link.label }}</a>
        </div>
      </div>
    </footer>
  </div>
</template>
