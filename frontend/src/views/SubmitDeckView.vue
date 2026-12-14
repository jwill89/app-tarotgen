<script setup lang="ts">
/**
 * A visitor proposes a deck for an admin to approve. Leaving it half typed asks
 * first.
 */
import { byPrefixAndName } from '@/fontawesome'
import { ref, computed, onMounted } from 'vue'
import PageHeader from '@/components/PageHeader.vue'
import BaseSelect from '@/components/BaseSelect.vue'
import FieldError from '@/components/FieldError.vue'
import LoadFailed from '@/components/LoadFailed.vue'
import NumberField from '@/components/NumberField.vue'
import { MAX_CARDS } from '@/components/deckCards'
import { apiRequest } from '@/composables/apiClient'
import { useFormErrors } from '@/composables/useFormErrors'
import { useSubmissions } from '@/composables/useSubmissions'
import { useToasts } from '@/composables/useToasts'
import { useUnsavedChanges } from '@/composables/useUnsavedChanges'
import { useUser } from '@/composables/useUser'
import { endpoints } from '@/api/endpoints'
import type { DeckSystem } from '@/types'

const { isLoggedIn } = useUser()
const { submitDeck: sendDeck } = useSubmissions()
const toasts = useToasts()

const ids = {
  name: 'submit-deck-name',
  artist: 'submit-deck-artist',
  deck_system_id: 'submit-deck-system',
  additional_cards: 'submit-deck-additional-cards',
  purchase_url: 'submit-deck-purchase-url',
}
const { errors, formError, check, showRefusal, control } = useFormErrors(ids)

const name = ref('')
const artist = ref('')
const purchaseUrl = ref('')
const deckSystemId = ref<number | null>(null)
const additionalCards = ref(0)
const submitting = ref(false)
const submitted = ref(false)

const deckSystems = ref<DeckSystem[]>([])
const systemsFailure = ref('')
const systemsLoading = ref(false)

const deckSystemOptions = computed(() =>
  deckSystems.value.map((sys) => ({
    value: sys.deck_system_id,
    label: `${sys.name} — ${sys.total_cards} cards`,
  })),
)

async function loadDeckSystems(): Promise<void> {
  systemsLoading.value = true
  try {
    // Null when the answer has nothing readable in it.
    const res = await apiRequest<DeckSystem[] | null>(endpoints.deckSystems.list)
    if (!res.ok || res.data === null) {
      systemsFailure.value = `Couldn't load the deck systems.${res.ok ? '' : ` ${res.error}`}`
      return
    }
    systemsFailure.value = ''
    deckSystems.value = res.data
    const fallback = res.data.find((s) => s.short_name === 'RWS') ?? res.data[0]
    deckSystemId.value ??= fallback?.deck_system_id ?? null
  } finally {
    systemsLoading.value = false
  }
}

onMounted(loadDeckSystems)

useUnsavedChanges(
  () =>
    !submitted.value &&
    (name.value !== '' ||
      artist.value !== '' ||
      purchaseUrl.value !== '' ||
      additionalCards.value !== 0),
  "Leave this page? This deck hasn't been submitted, and what you entered will be lost.",
)

async function submitDeck(): Promise<void> {
  if (submitting.value) {
    return
  }
  const complete = check({
    name: !name.value.trim() && 'Enter the name of the deck.',
    artist: !artist.value.trim() && 'Enter the artist of the deck.',
    deck_system_id: deckSystemId.value === null && 'Choose a deck system.',
  })
  if (!complete || deckSystemId.value === null) {
    return
  }

  submitting.value = true
  try {
    const res = await sendDeck({
      name: name.value.trim(),
      artist: artist.value.trim(),
      purchase_url: purchaseUrl.value.trim(),
      deck_system_id: deckSystemId.value,
      additional_cards: additionalCards.value,
    })
    if (res.ok) {
      submitted.value = true
      toasts.success('Deck submitted! It will be reviewed by an admin.')
    } else {
      showRefusal(res)
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <section class="section">
    <div class="container">
      <div class="columns is-centered">
        <div class="column is-8-desktop is-10-tablet">
          <PageHeader
            title="Submit a Deck"
            subtitle="Suggest a tarot deck to be added to TarotGen.io."
          />

          <template v-if="!isLoggedIn">
            <div class="myst-callout">
              <p>
                You must be
                <router-link :to="{ name: 'login', query: { redirect: '/submit-deck' } }"
                  >logged in</router-link
                >
                to submit a deck.
              </p>
            </div>
          </template>

          <template v-else-if="submitted">
            <div class="notification is-success">
              <p>
                <strong>Thank you!</strong> Your deck submission has been received and will be
                reviewed by an admin.
              </p>
            </div>
            <router-link :to="{ name: 'home' }" class="button is-link">
              <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['house']" /></span>
              <span>Back to Home</span>
            </router-link>
          </template>

          <template v-else>
            <div class="settings-panel">
              <div class="myst-callout">
                <p>
                  Submitted decks will be reviewed by an admin before they appear on the site.
                  Please include the deck name, artist, and the card system it uses.
                </p>
              </div>

              <div class="field">
                <label for="submit-deck-name" class="label"
                  >Deck Name <span class="has-text-danger">*</span></label
                >
                <div class="control">
                  <input
                    v-bind="control('name')"
                    id="submit-deck-name"
                    v-model="name"
                    class="input"
                    type="text"
                    placeholder="e.g. Rider-Waite-Smith"
                  />
                </div>
                <FieldError :control="ids.name" :message="errors.name" />
              </div>

              <div class="field">
                <label for="submit-deck-artist" class="label"
                  >Artist <span class="has-text-danger">*</span></label
                >
                <div class="control">
                  <input
                    v-bind="control('artist')"
                    id="submit-deck-artist"
                    v-model="artist"
                    class="input"
                    type="text"
                    placeholder="e.g. Pamela Colman Smith"
                  />
                </div>
                <FieldError :control="ids.artist" :message="errors.artist" />
              </div>

              <div class="field">
                <label for="submit-deck-system" class="label"
                  >Deck System <span class="has-text-danger">*</span></label
                >
                <LoadFailed
                  v-if="systemsFailure"
                  :message="systemsFailure"
                  :loading="systemsLoading"
                  @retry="loadDeckSystems"
                />
                <BaseSelect
                  v-else
                  id="submit-deck-system"
                  v-model="deckSystemId"
                  :options="deckSystemOptions"
                />
                <FieldError :control="ids.deck_system_id" :message="errors.deck_system_id" />
                <p class="help">
                  The card system this deck uses. Don't see yours?
                  <router-link :to="{ name: 'submit-deck-system' }"
                    >Submit a new deck system</router-link
                  >.
                </p>
              </div>

              <div class="field">
                <label for="submit-deck-additional-cards" class="label"
                  >Additional Cards
                  <span class="has-text-grey is-size-7 has-text-weight-normal"
                    >(optional)</span
                  ></label
                >
                <div class="control">
                  <NumberField
                    v-bind="control('additional_cards')"
                    v-model="additionalCards"
                    :min="0"
                    :max="MAX_CARDS"
                  />
                </div>
                <FieldError :control="ids.additional_cards" :message="errors.additional_cards" />
                <p class="help">
                  Extra cards beyond the deck system's standard count (e.g. bonus cards).
                </p>
              </div>

              <div class="field">
                <label for="submit-deck-purchase-url" class="label"
                  >Purchase URL
                  <span class="has-text-grey is-size-7 has-text-weight-normal"
                    >(optional)</span
                  ></label
                >
                <div class="control">
                  <input
                    v-bind="control('purchase_url')"
                    id="submit-deck-purchase-url"
                    v-model="purchaseUrl"
                    class="input"
                    type="url"
                    placeholder="https://..."
                  />
                </div>
                <FieldError :control="ids.purchase_url" :message="errors.purchase_url" />
                <p class="help">A link where this deck can be purchased, if known.</p>
              </div>

              <div v-if="formError" class="notification is-danger is-light" role="alert">
                {{ formError }}
              </div>

              <div class="field">
                <button
                  type="button"
                  class="button is-primary"
                  :class="{ 'is-loading': submitting }"
                  :disabled="submitting"
                  @click="submitDeck"
                >
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['paper-plane']"
                  /></span>
                  <span>Submit Deck</span>
                </button>
              </div>
            </div>
          </template>
        </div>
      </div>
    </div>
  </section>
</template>
