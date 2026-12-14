<script setup lang="ts">
/**
 * Add a deck system (/admin/deck-systems/new) or edit one (/admin/deck-systems/:id/edit),
 * on a page of its own: the editor is in the URL, and Save, Cancel and the link
 * back all return to the page the system is listed on the way the admin came
 * (useReturnTo): the list, or the submission queue for one not yet approved.
 * Leaving with unsaved changes asks first: a 78-card list is a lot to lose. So
 * does lowering the total keep what the cut cards held (useKeptRows).
 */
import { byPrefixAndName } from '@/fontawesome'
import { computed, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useAdminApi } from '@/composables/useApi'
import { useFormErrors } from '@/composables/useFormErrors'
import { useKeptRows } from '@/composables/useKeptRows'
import { useReturnTo } from '@/composables/useReturnTo'
import { useSubmissions } from '@/composables/useSubmissions'
import { useToasts } from '@/composables/useToasts'
import { useUnsavedChanges } from '@/composables/useUnsavedChanges'
import { endpoints } from '@/api/endpoints'
import AdminListPage from '@/components/admin/AdminListPage.vue'
import DeckCardListEditor from '@/components/DeckCardListEditor.vue'
import FieldError from '@/components/FieldError.vue'
import LoadFailed from '@/components/LoadFailed.vue'
import NumberField from '@/components/NumberField.vue'
import {
  emptyCard,
  MAX_CARDS,
  missingNamesMessage,
  type DeckCardListEditorApi,
} from '@/components/deckCards'
import type { DeckSystemCard, DeckSystemWithCards } from '@/types'

const LIST = { name: 'admin-deck-systems' }
const QUEUE = { name: 'admin-deck-system-submissions' }

/** What the editor changes; the rest of a system is the server's. */
interface DeckSystemForm {
  name: string
  short_name: string
  total_cards: number
  cards: DeckSystemCard[]
}

const { resize } = useKeptRows((index) => emptyCard(index + 1))

const route = useRoute()
const api = useAdminApi()
const returnTo = useReturnTo()
const { submitDeckSystem } = useSubmissions()
const toasts = useToasts()

/**
 * The id in the URL; none when adding a system. Read once: no link leads from
 * one editor to another, so the page is never reused for a different system.
 */
const id = typeof route.params.id === 'string' ? route.params.id : null
/** The system being edited, as loaded; null when adding one. */
const system = ref<DeckSystemWithCards | null>(null)
const form = ref<DeckSystemForm | null>(id === null ? blankForm() : null)
const state = ref<'loading' | 'ready' | 'missing' | 'failed'>(id === null ? 'ready' : 'loading')
const loadError = ref('')
const loading = ref(false)
const saving = ref(false)
const cardEditor = useTemplateRef<DeckCardListEditorApi>('cardEditor')

const ids = {
  name: 'admin-system-name',
  short_name: 'admin-system-short-name',
  total_cards: 'admin-system-total-cards',
}
const { errors, formError, check, showRefusal, control } = useFormErrors(ids)

/** The form as last loaded or saved: anything else is unsaved. */
let savedForm = JSON.stringify(form.value)

useUnsavedChanges(
  () => form.value !== null && JSON.stringify(form.value) !== savedForm,
  "Leave this page? Your changes to this deck system haven't been saved and will be lost.",
)

/** A submission is listed in the queue until it is approved; every other system in the list. */
const pendingSubmission = computed(() => system.value?.approved === false)
const home = computed(() => (pendingSubmission.value ? QUEUE : LIST))
const back = computed(() => ({
  to: home.value,
  label: pendingSubmission.value ? 'Back to Submissions' : 'Back to Deck Systems',
  returning: true,
}))

const title = computed(() => {
  if (id === null) {
    return 'Add Deck System'
  }
  return state.value === 'missing' ? 'Deck System Not Found' : 'Edit Deck System'
})
const subtitle = computed(() =>
  pendingSubmission.value ? 'A submission waiting for review: not yet approved.' : undefined,
)

/** A form with one row for each card its total names, whatever `cards` holds. */
function withRows(system: DeckSystemForm): DeckSystemForm {
  const cards = [...system.cards]
  resize(cards, system.total_cards)
  return { ...system, cards }
}

function blankForm(): DeckSystemForm {
  return withRows({ name: '', short_name: '', total_cards: 78, cards: [] })
}

async function loadSystem(systemId: string): Promise<void> {
  // Only a whole number names a system; anything else can't be one.
  if (!/^\d+$/.test(systemId)) {
    state.value = 'missing'
    return
  }
  loading.value = true
  try {
    const result = await api.getResult<DeckSystemWithCards>(
      endpoints.admin.deckSystems.byId(systemId),
    )
    if (result.ok) {
      const loaded = result.data
      system.value = loaded
      form.value = withRows({
        name: loaded.name,
        short_name: loaded.short_name,
        total_cards: loaded.total_cards,
        cards: loaded.cards,
      })
      savedForm = JSON.stringify(form.value)
      state.value = 'ready'
    } else if (result.status === 404) {
      state.value = 'missing'
    } else if (result.status !== 401) {
      // A 401 has already gone to the login page.
      loadError.value = result.error
      state.value = 'failed'
    }
  } finally {
    loading.value = false
  }
}

watch(
  () => form.value?.total_cards,
  (total) => {
    if (form.value) {
      resize(form.value.cards, total)
    }
  },
)

/** Save the form once every field and card has its name, then return. */
async function save(edited: DeckSystemForm): Promise<void> {
  if (saving.value) {
    return
  }
  const named = check({
    name: !edited.name.trim() && 'Enter a name for the system.',
    short_name: !edited.short_name.trim() && 'Enter a short name.',
  })
  formError.value = missingNamesMessage(edited.cards) ?? ''
  if (!named) {
    return
  }
  if (formError.value) {
    cardEditor.value?.revealFirstMissing()
    return
  }

  const payload = {
    name: edited.name,
    short_name: edited.short_name,
    total_cards: edited.total_cards,
    cards: edited.cards,
  }
  saving.value = true
  try {
    // There is no admin create route: an admin's submission is approved on arrival.
    const result =
      system.value === null
        ? await submitDeckSystem(payload)
        : await api.sendResult(
            'PUT',
            endpoints.admin.deckSystems.byId(system.value.deck_system_id),
            payload,
          )
    if (!result.ok) {
      showRefusal(result)
      return
    }
    toasts.success(system.value === null ? 'Deck system created.' : 'Deck system updated.')
    // Saved: nothing left to lose, so leaving doesn't ask.
    savedForm = JSON.stringify(edited)
    returnTo(home.value)
  } finally {
    saving.value = false
  }
}

onMounted(() => {
  if (id !== null) {
    void loadSystem(id)
  }
})
</script>

<template>
  <AdminListPage :title="title" :subtitle="subtitle" :back="back">
    <p v-if="state === 'loading'" class="has-text-grey">
      <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['spinner']" spin /></span>
      <span>Loading the deck system…</span>
    </p>

    <div v-else-if="state === 'missing'" class="settings-panel">
      <p>There is no deck system #{{ id }}. It may have been deleted.</p>
    </div>

    <LoadFailed
      v-else-if="state === 'failed' && id !== null"
      :message="`Couldn't load the deck system. ${loadError}`"
      :loading="loading"
      @retry="loadSystem(id)"
    />

    <div v-else-if="form" class="settings-panel">
      <div class="columns">
        <div class="column is-4">
          <div class="field">
            <label for="admin-system-name" class="label"
              >Name <span class="has-text-danger">*</span></label
            >
            <input
              v-bind="control('name')"
              v-model="form.name"
              class="input"
              placeholder="e.g. Rider-Waite-Smith"
            />
            <FieldError :control="ids.name" :message="errors.name" />
          </div>
        </div>
        <div class="column is-4">
          <div class="field">
            <label for="admin-system-short-name" class="label"
              >Short Name <span class="has-text-danger">*</span></label
            >
            <input
              v-bind="control('short_name')"
              v-model="form.short_name"
              class="input"
              placeholder="e.g. RWS"
            />
            <FieldError :control="ids.short_name" :message="errors.short_name" />
          </div>
        </div>
        <div class="column is-4">
          <div class="field">
            <label for="admin-system-total-cards" class="label"
              >Total Cards <span class="has-text-danger">*</span></label
            >
            <NumberField
              v-bind="control('total_cards')"
              v-model="form.total_cards"
              :min="1"
              :max="MAX_CARDS"
            />
            <FieldError :control="ids.total_cards" :message="errors.total_cards" />
          </div>
        </div>
      </div>

      <DeckCardListEditor
        ref="cardEditor"
        v-model="form.cards"
        heading-tag="h5"
        max-height="600px"
        :initial-open="system === null ? ['0'] : []"
      >
        <template #hint>
          <p class="mb-4 has-text-grey is-size-7">
            Each card needs a name at minimum. Other fields are optional.
          </p>
        </template>
      </DeckCardListEditor>

      <div v-if="formError" class="notification is-danger is-light mt-5" role="alert">
        {{ formError }}
      </div>

      <div class="buttons is-right mt-5">
        <button type="button" class="button" :disabled="saving" @click="returnTo(home)">
          Cancel
        </button>
        <button
          type="button"
          class="button is-success"
          :class="{ 'is-loading': saving }"
          :disabled="saving"
          @click="save(form)"
        >
          <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['floppy-disk']" /></span>
          <span>{{ system === null ? 'Create' : 'Save' }}</span>
        </button>
      </div>
    </div>
  </AdminListPage>
</template>
