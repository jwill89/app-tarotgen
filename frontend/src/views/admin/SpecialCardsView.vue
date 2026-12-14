<script setup lang="ts">
import AdminListPage from '@/components/admin/AdminListPage.vue'
import AdminSearchField from '@/components/admin/AdminSearchField.vue'
import { byPrefixAndName } from '@/fontawesome'
import { ref, computed, onMounted } from 'vue'
import { useAdminApi } from '@/composables/useApi'
import { adminListFrom, useAdminList, type AdminListAnswer } from '@/composables/useAdminList'
import { useBusyRows } from '@/composables/useBusyRows'
import { endpoints } from '@/api/endpoints'
import { useConfirm } from '@/composables/useConfirm'
import { useDataTable } from '@/composables/useDataTable'
import { useEditDialog } from '@/composables/useEditDialog'
import { useFormErrors } from '@/composables/useFormErrors'
import BaseModal from '@/components/BaseModal.vue'
import FieldError from '@/components/FieldError.vue'
import IconButton from '@/components/IconButton.vue'
import NumberField from '@/components/NumberField.vue'
import BaseSelect from '@/components/BaseSelect.vue'
import SortableTh from '@/components/admin/SortableTh.vue'
import type { SpecialCard, Deck } from '@/types'

/** What the dialog edits: a card, whose deck and ID a new one starts without. */
type CardForm = Omit<SpecialCard, 'deck_id' | 'card_id'> & {
  deck_id: number | null
  card_id: number | undefined
}

const api = useAdminApi()
const { confirm } = useConfirm()

const decks = useAdminList<Deck>('the decks', () => endpoints.admin.decks.list)
const specialCards = adminListFrom<SpecialCard, undefined>(
  'the special cards',
  readCards,
  undefined,
)
const filterDeckId = ref<number | null>(null)
const { isBusy, run } = useBusyRows<string>()

/** Whether the dialog adds a card; an existing one keeps its deck and ID. */
const isNew = ref(false)
const {
  form: cardForm,
  saving,
  open: openDialog,
  close: closeEdit,
  save,
} = useEditDialog<CardForm>("Your changes to this card haven't been saved and will be lost.")
const { errors, formError, check, showRefusal, clearErrors, control } = useFormErrors({
  deck_id: 'special-deck',
  card_id: 'special-card-id',
  name: 'special-name',
  keywords: 'special-keywords',
  meaning: 'special-meaning',
  advice: 'special-advice',
  keywords_reversed: 'special-keywords-reversed',
  meaning_reversed: 'special-meaning-reversed',
  advice_reversed: 'special-advice-reversed',
})

const deckLookup = computed(() => {
  const map: Partial<Record<number, Deck>> = {}
  decks.rows.forEach((d) => {
    map[d.deck_id] = d
  })
  return map
})

// First narrow by the deck dropdown, then apply search + sort.
const deckFiltered = computed(() =>
  filterDeckId.value === null
    ? specialCards.rows
    : specialCards.rows.filter((c) => c.deck_id === filterDeckId.value),
)

// Plain deck options for the modal's deck picker.
const deckOptions = computed(() => decks.rows.map((d) => ({ value: d.deck_id, label: d.name })))

// Filter picker (Reka Select via BaseSelect): 0 is the "All Decks" sentinel, so
// filterDeckId stays number | null and the fetch/filter null-checks are unchanged.
const filterDeckOptions = computed(() => [
  { value: 0, label: 'All Decks' },
  ...decks.rows.map((d) => ({ value: d.deck_id, label: d.name })),
])
const filterDeckModel = computed<number>({
  get: () => filterDeckId.value ?? 0,
  set: (v) => {
    filterDeckId.value = v === 0 ? null : v
  },
})

const {
  search,
  sortKey,
  sortDir,
  rows: visibleCards,
  toggleSort,
} = useDataTable(deckFiltered, {
  searchText: (c) => `${c.name} ${c.card_id} ${deckLookup.value[c.deck_id]?.name ?? ''}`,
  sortAccessors: {
    deck: (c) => deckLookup.value[c.deck_id]?.name ?? '',
    card_id: (c) => c.card_id,
    name: (c) => c.name,
  },
  initialSort: 'deck',
})

/**
 * Special cards are nested under decks (`/decks/{id}/special-cards`), so the
 * list is every deck's, one request each: always every deck, whatever the
 * filter, which only picks from the rows. A deck whose request fails keeps the
 * rows it had, and is named.
 */
async function readCards(): Promise<AdminListAnswer<SpecialCard>> {
  if (!(await decks.load())) {
    return { rows: null, failure: decks.failure }
  }
  const read = await Promise.all(
    decks.rows.map(async (deck) => ({
      deck,
      result: await api.getResult<SpecialCard[]>(endpoints.admin.decks.specialCards(deck.deck_id)),
    })),
  )
  const missed: string[] = []
  let why = ''
  const rows = read.flatMap(({ deck, result }) => {
    if (result.ok) {
      return result.data
    }
    missed.push(deck.name)
    why = result.error
    return specialCards.rows.filter((card) => card.deck_id === deck.deck_id)
  })
  if (missed.length === 0) {
    return { rows, failure: null }
  }
  const names = new Intl.ListFormat('en').format(missed)
  return { rows, failure: `Those of ${names} may be missing or out of date. ${why}` }
}

/** A card's key in the table: its ID is only unique within its deck. */
const cardKey = (card: SpecialCard): string => `${card.deck_id}-${card.card_id}`

function openAdd() {
  isNew.value = true
  clearErrors()
  openDialog({
    deck_id: filterDeckId.value ?? decks.rows[0]?.deck_id ?? null,
    card_id: undefined,
    name: '',
    keywords: null,
    meaning: null,
    advice: null,
    keywords_reversed: null,
    meaning_reversed: null,
    advice_reversed: null,
  })
}

function openEdit(card: SpecialCard) {
  isNew.value = false
  clearErrors()
  openDialog({ ...card })
}

async function saveCard() {
  await save(async (form) => {
    const { deck_id: deckId, card_id: cardId } = form
    const complete = check({
      deck_id: deckId === null && 'Choose the deck this card belongs to.',
      card_id: cardId === undefined && 'Enter a card ID.',
      name: !form.name.trim() && 'Enter a name for the card.',
    })
    if (!complete || deckId === null || cardId === undefined) {
      return false
    }
    const result = isNew.value
      ? await api.sendResult(
          'POST',
          endpoints.admin.decks.specialCards(deckId),
          form,
          'Special card created.',
        )
      : await api.sendResult(
          'PUT',
          endpoints.admin.decks.specialCardById(deckId, cardId),
          form,
          'Special card updated.',
        )
    if (!result.ok) {
      showRefusal(result)
      return false
    }
    void specialCards.load()
    return true
  })
}

async function deleteCard(card: SpecialCard) {
  const deckName = deckLookup.value[card.deck_id]?.name ?? `deck ${card.deck_id}`
  const ok = await confirm({
    title: 'Delete special card',
    message: `Delete "${card.name}" (Card ID ${card.card_id}) from ${deckName}? This cannot be undone.`,
    confirmLabel: 'Delete',
    danger: true,
  })
  if (!ok) {
    return
  }
  await run(cardKey(card), async () => {
    const deleted = await api.del(
      endpoints.admin.decks.specialCardById(card.deck_id, card.card_id),
      'Special card deleted.',
    )
    if (deleted) {
      await specialCards.load()
    }
  })
}

onMounted(() => {
  void specialCards.load()
})
</script>

<template>
  <AdminListPage
    title="Manage Special Cards"
    subtitle="Manage extra cards specific to certain decks."
    :list="specialCards"
  >
    <template #actions>
      <button type="button" class="button is-primary" @click="openAdd">
        <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['plus']" /></span>
        <span>Add Special Card</span>
      </button>
    </template>

    <div class="columns">
      <div class="column is-4">
        <div class="field">
          <label for="special-filter-by-deck" class="label">Filter by Deck</label>
          <BaseSelect
            id="special-filter-by-deck"
            v-model="filterDeckModel"
            :options="filterDeckOptions"
          />
        </div>
      </div>
      <div class="column is-8">
        <AdminSearchField
          v-model="search"
          label="Search"
          placeholder="Search by name, card ID, or deck..."
        />
      </div>
    </div>

    <div class="settings-panel">
      <div class="table-container">
        <table class="table is-fullwidth is-hoverable is-striped">
          <thead>
            <tr>
              <SortableTh
                label="Deck"
                sort-key="deck"
                :active-key="sortKey"
                :dir="sortDir"
                @sort="toggleSort"
              />
              <th>System</th>
              <SortableTh
                label="Card ID"
                sort-key="card_id"
                :active-key="sortKey"
                :dir="sortDir"
                @sort="toggleSort"
              />
              <SortableTh
                label="Name"
                sort-key="name"
                :active-key="sortKey"
                :dir="sortDir"
                @sort="toggleSort"
              />
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="card in visibleCards" :key="cardKey(card)">
              <td>{{ deckLookup[card.deck_id]?.name ?? card.deck_id }}</td>
              <td>
                <span class="data-chip">{{
                  deckLookup[card.deck_id]?.system_short_name ?? '—'
                }}</span>
              </td>
              <td>{{ card.card_id }}</td>
              <td>{{ card.name }}</td>
              <td>
                <div class="row-actions">
                  <IconButton
                    :icon="byPrefixAndName.fas['pen-to-square']"
                    label="Edit"
                    @click="openEdit(card)"
                  />
                  <IconButton
                    :icon="byPrefixAndName.fas['trash']"
                    label="Delete"
                    intent="danger"
                    :loading="isBusy(cardKey(card))"
                    @click="deleteCard(card)"
                  />
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    <p v-if="specialCards.rows.length === 0 && !specialCards.failure" class="has-text-grey">
      No special cards yet. Click "Add Special Card" to create one.
    </p>
    <p v-else-if="specialCards.rows.length > 0 && visibleCards.length === 0" class="has-text-grey">
      No special cards found.
    </p>
  </AdminListPage>

  <!-- Add/Edit Modal -->
  <BaseModal
    :active="cardForm !== null"
    :title="isNew ? 'Add Special Card' : 'Edit Special Card'"
    max-width="600px"
    @close="closeEdit"
  >
    <template v-if="cardForm">
      <div class="field">
        <label for="special-deck" class="label">Deck</label>
        <BaseSelect
          id="special-deck"
          v-model="cardForm.deck_id"
          :options="deckOptions"
          :disabled="!isNew"
          placeholder="Select a deck…"
        />
        <FieldError control="special-deck" :message="errors.deck_id" />
      </div>
      <div class="field">
        <label for="special-card-id" class="label">Card ID</label>
        <NumberField
          v-bind="control('card_id')"
          v-model="cardForm.card_id"
          :min="1"
          :disabled="!isNew"
        />
        <FieldError control="special-card-id" :message="errors.card_id" />
      </div>
      <div class="field">
        <label for="special-name" class="label">Name</label>
        <input v-bind="control('name')" v-model="cardForm.name" class="input" />
        <FieldError control="special-name" :message="errors.name" />
      </div>
      <div class="field">
        <label for="special-keywords" class="label">Keywords</label>
        <input
          v-bind="control('keywords')"
          v-model="cardForm.keywords"
          class="input"
          placeholder="comma, separated, keywords"
        />
        <FieldError control="special-keywords" :message="errors.keywords" />
      </div>
      <div class="field">
        <label for="special-meaning" class="label">Meaning</label>
        <textarea
          v-bind="control('meaning')"
          id="special-meaning"
          v-model="cardForm.meaning"
          class="textarea"
          rows="3"
        ></textarea>
        <FieldError control="special-meaning" :message="errors.meaning" />
      </div>
      <div class="field">
        <label for="special-advice" class="label">Advice</label>
        <textarea
          v-bind="control('advice')"
          id="special-advice"
          v-model="cardForm.advice"
          class="textarea"
          rows="3"
        ></textarea>
        <FieldError control="special-advice" :message="errors.advice" />
      </div>
      <div class="field">
        <label for="special-keywords-reversed" class="label">Keywords (Reversed)</label>
        <input
          v-bind="control('keywords_reversed')"
          v-model="cardForm.keywords_reversed"
          class="input"
          placeholder="comma, separated, keywords"
        />
        <FieldError control="special-keywords-reversed" :message="errors.keywords_reversed" />
      </div>
      <div class="field">
        <label for="special-meaning-reversed" class="label">Meaning (Reversed)</label>
        <textarea
          v-bind="control('meaning_reversed')"
          id="special-meaning-reversed"
          v-model="cardForm.meaning_reversed"
          class="textarea"
          rows="3"
        ></textarea>
        <FieldError control="special-meaning-reversed" :message="errors.meaning_reversed" />
      </div>
      <div class="field">
        <label for="special-advice-reversed" class="label">Advice (Reversed)</label>
        <textarea
          v-bind="control('advice_reversed')"
          id="special-advice-reversed"
          v-model="cardForm.advice_reversed"
          class="textarea"
          rows="3"
        ></textarea>
        <FieldError control="special-advice-reversed" :message="errors.advice_reversed" />
      </div>
    </template>

    <template #footer>
      <p v-if="formError" class="has-text-danger is-flex-grow-1" role="alert">{{ formError }}</p>
      <button type="button" class="button" :disabled="saving" @click="closeEdit">Cancel</button>
      <button
        type="button"
        class="button is-success"
        :class="{ 'is-loading': saving }"
        :disabled="saving"
        @click="saveCard"
      >
        <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['floppy-disk']" /></span>
        <span>{{ isNew ? 'Create' : 'Save' }}</span>
      </button>
    </template>
  </BaseModal>
</template>
