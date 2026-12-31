<script setup lang="ts">
/**
 * Оболочка секции витрины.
 *
 * Заголовок, отступы и максимальная ширина живут здесь, а не в каждом
 * виджете: иначе у десяти виджетов получается десять разных отступов.
 * `flush` — для полноширинных блоков (герой, промо-полоса), которым нужен
 * свой фон во всю ширину окна.
 */
withDefaults(
  defineProps<{
    title?: string
    subtitle?: string
    /** Полноширинный блок: без контейнера и горизонтальных отступов. */
    flush?: boolean
    /** Отключить нижний отступ (последняя секция перед подвалом). */
    tight?: boolean
  }>(),
  { flush: false, tight: false },
)
</script>

<template>
  <!--
    Вертикальные отступы сжаты: было `py-10 sm:py-14` (112px между секциями),
    и между hero и афишей получалась полоса пустоты в треть экрана. Витрина
    должна листаться от постера к постеру, а не от отступа к отступу.
  -->
  <section :class="['relative', tight ? 'py-5 sm:py-7' : 'py-8 sm:py-12']">
    <div v-if="flush"><slot /></div>
    <div v-else class="mx-auto max-w-content px-4 sm:px-6">
      <header v-if="title || subtitle" class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div class="min-w-0">
          <h2 v-if="title" class="text-balance font-storefront-display text-[1.75rem] font-bold leading-[1.2] tracking-tight text-content sm:text-[2.125rem]">
            {{ title }}
          </h2>
          <p v-if="subtitle" class="mt-1.5 max-w-2xl text-pretty text-[0.9375rem] leading-relaxed text-muted sm:text-[1rem]">{{ subtitle }}</p>
        </div>
        <div class="flex-none"><slot name="aside" /></div>
      </header>
      <slot />
    </div>
  </section>
</template>
