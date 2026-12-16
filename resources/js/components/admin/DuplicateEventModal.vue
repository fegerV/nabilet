<script setup lang="ts">
/**
 * Дублирование мероприятия: выбор данных для переноса.
 *
 * Продажи, заказы, билеты и бронирования не переносятся никогда — копия
 * создаётся черновиком. Сеансы получают пустой инвентарь с ценами исходника
 * (если выбраны), но статус `draft` и пустые окна продаж.
 */
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import NModal from '@/components/ui/NModal.vue'
import NButton from '@/components/ui/NButton.vue'
import NCheckbox from '@/components/ui/NCheckbox.vue'
import NInput from '@/components/ui/NInput.vue'
import { send } from '@/lib/api'
import { useUiStore } from '@/stores/ui'

const props = defineProps<{
  open: boolean
  eventId: number | null
  eventTitle: string
}>()

const emit = defineEmits<{ 'update:open': [value: boolean] }>()

const router = useRouter()
const ui = useUiStore()

const sessions = ref(true)
const prices = ref(true)
const translations = ref(true)
const gallery = ref(true)
const artists = ref(true)
const ticketTemplate = ref(true)
const saving = ref(false)
const error = ref<string | null>(null)
/** Новая дата основной сеанса (пусто — оставить прежние даты). */
const startsAt = ref('')

function reset(): void {
  startsAt.value = ''
  sessions.value = true
  prices.value = true
  translations.value = true
  gallery.value = true
  artists.value = true
  ticketTemplate.value = true
  error.value = null
}

watch(
  () => props.open,
  (open) => {
    if (open) reset()
  },
)

function close(): void {
  emit('update:open', false)
}

async function submit(): Promise<void> {
  if (saving.value || props.eventId === null) return
  saving.value = true
  error.value = null
  try {
    const res = await send<{ id: number }>(`/events/${props.eventId}/duplicate`, 'POST', {
      include_sessions: sessions.value,
      include_prices: prices.value,
      include_translations: translations.value,
      include_gallery: gallery.value,
      include_artists: artists.value,
      include_ticket_template: ticketTemplate.value,
      ...(startsAt.value ? { starts_at: startsAt.value } : {}),
    })
    const saved = (res as unknown as { data?: { id: number } }).data ?? res
    const newId = (saved as { id: number }).id
    ui.notify('mint', 'Мероприятие продублировано', 'Копия создана черновиком.')
    close()
    router.push(`/admin/events/${newId}`)
  } catch (err) {
    error.value = err instanceof Error ? err.message : String(err)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <NModal
    :open="open"
    title="Дублировать мероприятие"
    :description="`Копия «${eventTitle}» создаётся черновиком. Заказы, билеты, продажи и бронирования не переносятся.`"
    size="md"
    @update:open="close"
  >
    <div v-if="error" class="mb-3 rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 py-2 text-sm text-rose-400">
      {{ error }}
    </div>

    <div class="space-y-3">
      <NInput
        v-model="startsAt"
        label="Новая дата проведения"
        type="date"
        hint="Необязательно. Время основных сеансов сохранится, остальные сеансы сдвинутся на тот же срок."
      />
      <NCheckbox v-model="sessions" label="Сеансы и зал" description="Новые сеансы с инвентарём из схемы зала; статус — черновик" />
      <NCheckbox
        v-model="prices"
        :disabled="!sessions"
        label="Цены"
        description="Перенести цены мест и стоячих зон из исходного мероприятия"
      />
      <NCheckbox v-model="ticketTemplate" label="Макет билета" description="Назначить тот же макет, что у исходника" />
      <NCheckbox v-model="translations" label="Переводы" description="Название и описания на других языках" />
      <NCheckbox v-model="gallery" label="Галерея" description="Дополнительные фото и видео" />
      <NCheckbox v-model="artists" label="Исполнители" description="Связанные артисты" />
    </div>

    <template #footer>
      <NButton variant="secondary" @click="close">Отмена</NButton>
      <NButton variant="accent" :loading="saving" @click="submit">Создать копию</NButton>
    </template>
  </NModal>
</template>
