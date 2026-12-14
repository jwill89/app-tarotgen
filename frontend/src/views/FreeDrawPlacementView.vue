<script setup lang="ts">
import { byPrefixAndName } from '@/fontawesome'
import type { IconDefinition } from '@fortawesome/fontawesome-svg-core'
import { ref, computed, nextTick, onMounted, useTemplateRef } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useDecks } from '@/composables/useDecks'
import { useFormErrors } from '@/composables/useFormErrors'
import { useUser } from '@/composables/useUser'
import { useUserSpreads } from '@/composables/useUserSpreads'
import { useReadings } from '@/composables/useReadings'
import { useSubmissions } from '@/composables/useSubmissions'
import { useToasts } from '@/composables/useToasts'
import { useUnsavedChanges } from '@/composables/useUnsavedChanges'
import { cardAspectStyle } from '@/utils/cardAspect'
import { cardImageUrls } from '@/utils/cardImages'
import { cardLabel } from '@/utils/deck'
import FieldError from '@/components/FieldError.vue'
import LoadFailed from '@/components/LoadFailed.vue'
import LoadingOverlay from '@/components/LoadingOverlay.vue'
import BaseModal from '@/components/BaseModal.vue'
import PageHeader from '@/components/PageHeader.vue'
import SegmentedControl from '@/components/SegmentedControl.vue'
import SpreadCanvasEditor from '@/components/SpreadCanvasEditor.vue'
import type { SpreadSlotBase } from '@/components/spreadCanvas'
import type { ApiResult } from '@/composables/apiClient'
import type { ReadingInfo } from '@/types'

const route = useRoute()
const router = useRouter()
const { decks, fetchDecks } = useDecks()
const { isLoggedIn, sessionEnded } = useUser()
const { createUserSpread } = useUserSpreads()
const { get: getReading, savePlacement } = useReadings()
const { submitSpread } = useSubmissions()
const toasts = useToasts()

const readingId = computed(() => route.params.id as string)

// Loading state
const loading = ref(true)
const saving = ref(false)
const loadError = ref('')
const readingInfo = ref<ReadingInfo | null>(null)
const deck = computed(
  () => decks.value.find((d) => d.deck_id === readingInfo.value?.deck_id) ?? null,
)

interface Slot extends SpreadSlotBase {
  cardId: number
  reversed: boolean
  cardName: string
}

// The drawn cards. Filled before the canvas mounts (the editor waits for the
// reading), then mutated in place.
const slots = ref<Slot[]>([])
const editor = useTemplateRef<{ resetHistory(): void }>('editor')

/** The layout the server has: anything else on the canvas is lost by leaving. */
const savedLayout = ref('')
useUnsavedChanges(
  () => savedLayout.value !== '' && JSON.stringify(slots.value) !== savedLayout.value,
  "Leave this page? The way you've arranged the cards hasn't been saved and will be lost.",
)

// True when the reading already had a placed spread (e.g. the owner drew more
// cards into it) — we then pre-place the existing cards, preserve the spread's
// name, and skip the "save as spread" prompt that the fresh free-draw flow shows.
const isExistingSpread = ref(false)
const existingSpreadName = ref('')

// Save-spread modal
const { errors, check, showRefusal, clearErrors, control, formError } = useFormErrors({
  name: 'freedraw-spread-name',
  description: 'freedraw-description',
})
const showSaveSpreadModal = ref(false)
const spreadName = ref('')
const spreadDescription = ref('')
type SaveMode = 'public' | 'personal'
const spreadSaveMode = ref<SaveMode>('personal')
const spreadSaveModeOptions: { value: SaveMode; label: string; icon: IconDefinition }[] = [
  { value: 'personal', label: 'Personal', icon: byPrefixAndName.fas.lock },
  { value: 'public', label: 'Public', icon: byPrefixAndName.fas.globe },
]
const spreadSaving = ref(false)

function toReading(): void {
  void router.push({ name: 'reading', params: { id: readingId.value } })
}

/** Turn away from a reading whose cards can't be placed here, to the reading itself. */
function backToReading(why: string): void {
  // Nothing here can be saved any more, so leaving has nothing to ask.
  savedLayout.value = ''
  toasts.warning(why)
  void router.replace({ name: 'reading', params: { id: readingId.value } })
}

async function load(): Promise<void> {
  loading.value = true
  loadError.value = ''
  const res = await getReading(readingId.value)
  loading.value = false

  if (!res.ok) {
    if (res.status === 404) {
      toasts.error("We couldn't find a reading with that code.", { detail: res })
      void router.replace({ name: 'home' })
    } else {
      loadError.value = res.error
    }
    return
  }
  if (res.data.locked) {
    backToReading('Enter the password to open this reading.')
    return
  }
  if (res.data.is_final) {
    backToReading('This reading is final and can no longer be edited.')
    return
  }
  if (!res.data.can_arrange) {
    backToReading("This reading's cards can't be arranged here. Only the reader who drew it can.")
    return
  }

  // Existing placement (if any), keyed by position order, so cards already
  // arranged into a spread come back pre-placed and only the new draws sit
  // in the tray awaiting placement.
  const info = res.data.reading_info
  const positions = info.spread?.positions ?? []
  isExistingSpread.value = positions.length > 0
  existingSpreadName.value = info.spread?.name ?? ''
  const byOrder = new Map(positions.map((p) => [p.order, p]))
  const arranged = slots.value
  const saved = info.draw.map((card, i): Slot => {
    const pos = byOrder.get(i + 1)
    return {
      title: pos?.title ?? '',
      x: pos?.x ?? 50,
      y: pos?.y ?? 50,
      rotation: pos?.rotation ?? 0,
      placed: pos !== undefined,
      cardId: card.card_id,
      reversed: card.reversed,
      cardName: cardLabel(card),
    }
  })
  savedLayout.value = JSON.stringify(saved)
  // Loading again after a refused save keeps what was arranged here.
  slots.value = saved.map((slot, i) => {
    const mine = arranged[i]
    return mine?.placed && mine.cardId === slot.cardId ? mine : slot
  })
  readingInfo.value = info
  await nextTick()
  editor.value?.resetHistory()
}

onMounted(() => {
  // Cached module-wide; only the cards' proportions wait for it.
  void fetchDecks()
  void load()
})

const allPlaced = computed(() => slots.value.length > 0 && slots.value.every((s) => s.placed))

function cardThumb(cardId: number): string {
  return readingInfo.value ? cardImageUrls(readingInfo.value.deck_id, cardId).thumb : ''
}

// Submit placement
async function finalizePlacement() {
  if (!allPlaced.value) {
    toasts.warning('Please place all cards on the canvas first.')
    return
  }

  saving.value = true
  const positions = slots.value.map((s: Slot) => ({
    title: s.title,
    x: s.x,
    y: s.y,
    rotation: s.rotation,
  }))
  const res = await savePlacement(
    readingId.value,
    positions,
    existingSpreadName.value || 'Free Draw Placement',
  )
  saving.value = false

  if (!res.ok) {
    await placementRefused(res)
    return
  }

  savedLayout.value = JSON.stringify(slots.value)
  toasts.success('Placement saved!')

  // Editing an existing spread (drew more cards): no need to re-offer
  // saving it as a reusable spread — go straight back to the reading.
  if (isExistingSpread.value) {
    toReading()
    return
  }

  // Fresh free draw: offer to save the layout as a reusable spread.
  clearErrors()
  showSaveSpreadModal.value = true
}

/**
 * Say why the layout wasn't saved. A reading changed elsewhere is loaded again
 * under the layout, so saving can be tried once more with the cards it has now.
 */
async function placementRefused(res: Extract<ApiResult<unknown>, { ok: false }>): Promise<void> {
  if (res.status === 409) {
    toasts.warning('This reading was changed somewhere else. Check the cards, then save again.', {
      detail: res,
    })
    await load()
    return
  }
  if ([401, 403, 404].includes(res.status) && (await sessionEnded())) {
    toasts.error(
      "You've been signed out, so the layout wasn't saved. Log in again in another tab, then save it here.",
      { detail: res },
    )
    return
  }
  toasts.error(res.error, { detail: res })
}

// Save the spread (optional step after placement is saved)
async function saveSpread() {
  if (!check({ name: !spreadName.value.trim() && 'Enter a name for the spread.' })) {
    return
  }

  const payload = {
    name: spreadName.value.trim(),
    description: spreadDescription.value.trim(),
    card_count: slots.value.length,
    positions: slots.value.map((s: Slot, idx: number) => ({
      order: idx + 1,
      title: s.title,
      x: s.x,
      y: s.y,
      rotation: s.rotation,
    })),
  }
  const personal = spreadSaveMode.value === 'personal' && isLoggedIn.value

  spreadSaving.value = true
  const res = personal ? await createUserSpread(payload) : await submitSpread(payload)
  spreadSaving.value = false

  if (!res.ok) {
    // What was typed is nowhere else, so the dialog stays for another try.
    showRefusal(res)
    return
  }
  toasts.success(
    personal ? 'Spread saved to your personal collection!' : 'Spread submitted for review!',
  )
  showSaveSpreadModal.value = false
  toReading()
}

function skipSaveSpread() {
  showSaveSpreadModal.value = false
  toReading()
}
</script>

<template>
  <section v-if="loadError" class="section">
    <div class="container">
      <div class="columns is-centered">
        <div class="column is-5-desktop is-7-tablet">
          <PageHeader title="Arrange Your Draw" />
          <LoadFailed :message="`Couldn't load this reading. ${loadError}`" @retry="load" />
        </div>
      </div>
    </div>
  </section>

  <section v-else-if="readingInfo" class="section">
    <div class="container">
      <div class="columns is-centered">
        <div class="column is-10-desktop is-11-tablet">
          <PageHeader
            title="Arrange Your Draw"
            subtitle="Place your drawn cards on the canvas, name each position, and finalize the layout."
          />

          <div class="settings-panel">
            <SpreadCanvasEditor
              ref="editor"
              v-model="slots"
              :viewport-style="cardAspectStyle(deck)"
            >
              <template #card="{ item }">
                <img
                  :src="cardThumb(item.cardId)"
                  :class="{ reversed: item.reversed }"
                  class="fdp-card-img"
                  :alt="item.cardName"
                  draggable="false"
                  loading="lazy"
                />
              </template>

              <template #tray-token="{ item, index }">
                <span>{{ index + 1 }}</span>
                <span class="fdp-tray-name">{{
                  item.cardName.split(' ').slice(0, 2).join(' ')
                }}</span>
              </template>

              <template #edit-modal="{ item, index, close }">
                <BaseModal
                  :active="index !== null"
                  :title="
                    index !== null && item ? 'Position #' + (index + 1) + ' — ' + item.cardName : ''
                  "
                  max-width="26rem"
                  @close="close"
                >
                  <template v-if="item">
                    <div class="field">
                      <label for="freedraw-position-title" class="label"
                        >Position Title
                        <span class="has-text-grey is-size-7 has-text-weight-normal"
                          >(optional)</span
                        ></label
                      >
                      <input
                        id="freedraw-position-title"
                        v-model="item.title"
                        class="input"
                        placeholder="e.g. The Present"
                        autocomplete="off"
                      />
                    </div>
                  </template>
                  <template #footer>
                    <button type="button" class="button is-primary" @click="close">Done</button>
                  </template>
                </BaseModal>
              </template>
            </SpreadCanvasEditor>

            <!-- Finalize button -->
            <div class="field mt-4">
              <div class="buttons">
                <button
                  type="button"
                  class="button is-primary"
                  :class="{ 'is-loading': saving }"
                  :disabled="saving"
                  @click="finalizePlacement"
                >
                  <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['check']" /></span>
                  <span>Finalize Placement</span>
                </button>
                <button type="button" class="button" @click="toReading">
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['forward']"
                  /></span>
                  <span>Skip Placement</span>
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <LoadingOverlay v-if="loading" message="Loading your reading..." />
  <LoadingOverlay v-if="saving" message="Saving placement..." covers-nav />

  <!-- Save spread modal (appears after placement is saved) -->
  <BaseModal
    :active="showSaveSpreadModal"
    title="Save This Layout as a Spread?"
    max-width="32rem"
    :close-on-backdrop="false"
    @close="skipSaveSpread"
  >
    <p class="mb-4">
      Your reading has been saved. Would you like to also save this card layout as a reusable
      spread?
    </p>

    <div class="field">
      <label for="freedraw-spread-name" class="label">Spread Name</label>
      <input
        v-bind="control('name')"
        v-model="spreadName"
        class="input"
        placeholder="e.g. My Three-Card Pull"
        maxlength="100"
        autocomplete="off"
      />
      <FieldError control="freedraw-spread-name" :message="errors.name" />
    </div>

    <div class="field">
      <label for="freedraw-description" class="label"
        >Description
        <span class="has-text-grey is-size-7 has-text-weight-normal">(optional)</span></label
      >
      <textarea
        v-bind="control('description')"
        id="freedraw-description"
        v-model="spreadDescription"
        class="textarea"
        rows="3"
        placeholder="Describe the spread layout..."
      ></textarea>
      <FieldError control="freedraw-description" :message="errors.description" />
    </div>

    <div v-if="isLoggedIn" class="field">
      <span id="freedraw-save-as" class="label">Save As</span>
      <SegmentedControl
        v-model="spreadSaveMode"
        :options="spreadSaveModeOptions"
        aria-labelledby="freedraw-save-as"
      />
      <p v-if="spreadSaveMode === 'personal'" class="help">Saved to your personal collection.</p>
      <p v-else class="help">Submitted for review to become a public spread.</p>
    </div>

    <p v-if="formError" class="notification is-danger is-light" role="alert">{{ formError }}</p>

    <template #footer>
      <button type="button" class="button" @click="skipSaveSpread">Skip</button>
      <button
        type="button"
        class="button is-primary"
        :class="{ 'is-loading': spreadSaving }"
        :disabled="spreadSaving"
        @click="saveSpread"
      >
        <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['floppy-disk']" /></span>
        <span>Save Spread</span>
      </button>
    </template>
  </BaseModal>
</template>

<style scoped>
.fdp-card-img {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  border-radius: 8px;
}

.fdp-card-img.reversed {
  transform: rotate(180deg);
}

.fdp-tray-name {
  font-size: 0.6rem;
  color: var(--myst-text-muted);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 100%;
}
</style>
