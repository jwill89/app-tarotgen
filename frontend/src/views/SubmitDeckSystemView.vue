<script setup lang="ts">
/**
 * A visitor proposes a deck system: its name and every card's, for an admin to
 * approve. The card list is long, so leaving it half typed asks first, and
 * lowering the total keeps what the cut cards held.
 */
import { byPrefixAndName } from '@/fontawesome'
import { ref, watch, useTemplateRef } from 'vue'
import PageHeader from '@/components/PageHeader.vue'
import NumberField from '@/components/NumberField.vue'
import FieldError from '@/components/FieldError.vue'
import DeckCardListEditor from '@/components/DeckCardListEditor.vue'
import {
  emptyCard,
  MAX_CARDS,
  missingNamesMessage,
  type DeckCardListEditorApi,
} from '@/components/deckCards'
import { useFormErrors } from '@/composables/useFormErrors'
import { useKeptRows } from '@/composables/useKeptRows'
import { useUser } from '@/composables/useUser'
import { useSubmissions } from '@/composables/useSubmissions'
import { useToasts } from '@/composables/useToasts'
import { useUnsavedChanges } from '@/composables/useUnsavedChanges'
import type { DeckSystemCard } from '@/types'

const { isLoggedIn } = useUser()
const { submitDeckSystem } = useSubmissions()
const toasts = useToasts()

const ids = {
  name: 'submit-system-name',
  short_name: 'submit-system-short-name',
  total_cards: 'submit-system-total-cards',
}
const { errors, formError, check, showRefusal, control } = useFormErrors(ids)

const name = ref('')
const shortName = ref('')
const totalCards = ref(78)
const cards = ref<DeckSystemCard[]>([])
const submitting = ref(false)
const submitted = ref(false)
const cardEditor = useTemplateRef<DeckCardListEditorApi>('cardEditor')

const { resize } = useKeptRows((index) => emptyCard(index + 1))
watch(totalCards, (total) => resize(cards.value, total), { immediate: true })

const formState = (): string => JSON.stringify([name.value, shortName.value, cards.value])
const blankState = formState()

useUnsavedChanges(
  () => !submitted.value && formState() !== blankState,
  "Leave this page? This deck system hasn't been submitted, and what you entered will be lost.",
)

async function submitSystem(): Promise<void> {
  if (submitting.value) {
    return
  }
  const named = check({
    name: !name.value.trim() && 'Enter a name for the system.',
    short_name: !shortName.value.trim() && 'Enter a short name.',
  })
  formError.value = missingNamesMessage(cards.value) ?? ''
  if (!named) {
    return
  }
  if (formError.value) {
    cardEditor.value?.revealFirstMissing()
    return
  }

  submitting.value = true
  try {
    const res = await submitDeckSystem({
      name: name.value.trim(),
      short_name: shortName.value.trim(),
      total_cards: totalCards.value,
      cards: cards.value,
    })
    if (res.ok) {
      submitted.value = true
      toasts.success('Deck system submitted successfully!')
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
            title="Submit a Deck System"
            subtitle="Propose a new card naming system for decks on TarotGen.io."
          />

          <template v-if="!isLoggedIn">
            <div class="myst-callout">
              <p>
                You must be
                <router-link :to="{ name: 'login', query: { redirect: '/submit-deck-system' } }"
                  >logged in</router-link
                >
                to submit a deck system.
              </p>
            </div>
          </template>

          <template v-else-if="submitted">
            <div class="notification is-success">
              <p>
                <strong>Thank you!</strong> Your deck system submission has been received and will
                be reviewed by an admin.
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
                  A deck system defines the card names and meanings used by one or more decks. For
                  example, "Rider-Waite-Smith" and "Thoth" are two different deck systems. Each card
                  must have at least a name.
                </p>
              </div>

              <div class="columns">
                <div class="column is-5">
                  <div class="field">
                    <label for="submit-system-name" class="label"
                      >System Name <span class="has-text-danger">*</span></label
                    >
                    <div class="control">
                      <input
                        v-bind="control('name')"
                        id="submit-system-name"
                        v-model="name"
                        class="input"
                        type="text"
                        placeholder="e.g. Marseille"
                      />
                    </div>
                    <FieldError :control="ids.name" :message="errors.name" />
                  </div>
                </div>
                <div class="column is-4">
                  <div class="field">
                    <label for="submit-system-short-name" class="label"
                      >Short Name <span class="has-text-danger">*</span></label
                    >
                    <div class="control">
                      <input
                        v-bind="control('short_name')"
                        id="submit-system-short-name"
                        v-model="shortName"
                        class="input"
                        type="text"
                        placeholder="e.g. TdM"
                      />
                    </div>
                    <p class="help">A brief abbreviation shown in deck lists.</p>
                    <FieldError :control="ids.short_name" :message="errors.short_name" />
                  </div>
                </div>
                <div class="column is-3">
                  <div class="field">
                    <label for="submit-system-total-cards" class="label"
                      >Total Cards <span class="has-text-danger">*</span></label
                    >
                    <div class="control">
                      <NumberField
                        v-bind="control('total_cards')"
                        v-model="totalCards"
                        :min="1"
                        :max="MAX_CARDS"
                      />
                    </div>
                    <FieldError :control="ids.total_cards" :message="errors.total_cards" />
                  </div>
                </div>
              </div>

              <DeckCardListEditor ref="cardEditor" v-model="cards">
                <template #hint>
                  <p class="mb-4 has-text-grey">
                    Enter a name for each card. All other fields are optional but helpful.
                  </p>
                </template>
              </DeckCardListEditor>

              <div v-if="formError" class="notification is-danger is-light mt-5" role="alert">
                {{ formError }}
              </div>

              <div class="field mt-5">
                <button
                  type="button"
                  class="button is-primary"
                  :class="{ 'is-loading': submitting }"
                  :disabled="submitting"
                  @click="submitSystem"
                >
                  <span class="icon"
                    ><FontAwesomeIcon :icon="byPrefixAndName.fas['paper-plane']"
                  /></span>
                  <span>Submit Deck System</span>
                </button>
              </div>
            </div>
          </template>
        </div>
      </div>
    </div>
  </section>
</template>
