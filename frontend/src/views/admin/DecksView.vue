<script setup lang="ts">
import AdminListPage from '@/components/admin/AdminListPage.vue'
import AdminSearchField from '@/components/admin/AdminSearchField.vue'
import { byPrefixAndName } from '@/fontawesome'
import { ref, computed, onMounted } from 'vue'
import { useAdminApi } from '@/composables/useApi'
import { useAdminList } from '@/composables/useAdminList'
import { useAdminDeckSystems } from '@/composables/useAdminDeckSystems'
import { useBusyRows } from '@/composables/useBusyRows'
import { endpoints } from '@/api/endpoints'
import { useConfirm } from '@/composables/useConfirm'
import { useDataTable } from '@/composables/useDataTable'
import { useEditDialog } from '@/composables/useEditDialog'
import { useFormErrors } from '@/composables/useFormErrors'
import { useWebImages } from '@/composables/useWebImages'
import BaseModal from '@/components/BaseModal.vue'
import BaseSelect from '@/components/BaseSelect.vue'
import FieldError from '@/components/FieldError.vue'
import IconButton from '@/components/IconButton.vue'
import Tooltip from '@/components/Tooltip.vue'
import NumberField from '@/components/NumberField.vue'
import { MAX_CARDS } from '@/components/deckCards'
import SortableTh from '@/components/admin/SortableTh.vue'
import type { Deck } from '@/types'

/**
 * What the dialog edits. A deck's approval and its usable flag are left out:
 * they have buttons of their own, and sending them back as they were when the
 * dialog opened would undo a change made since.
 */
type DeckForm = Pick<
  Deck,
  'name' | 'artist' | 'purchase_url' | 'additional_cards' | 'card_aspect_w' | 'card_aspect_h'
> & { deck_system_id: number | null }

const api = useAdminApi()
const { confirm } = useConfirm()

const decks = useAdminList<Deck>('the decks', () => endpoints.admin.decks.list)
const pendingDecks = useAdminList<Deck>('the submitted decks', () => endpoints.admin.decks.pending)
const { systems: deckSystems } = useAdminDeckSystems()
const { isBusy, run } = useBusyRows<number>()

const { progress, generate, generateAll } = useWebImages()
// Apart from the other row actions: a deck can be edited while its images are made.
const { isBusy: isMakingImages, run: runImages } = useBusyRows<number>()

/** The deck the dialog is open on, or null when it adds one. */
const editedDeck = ref<Deck | null>(null)
const {
  form: deckForm,
  saving,
  open: openDialog,
  close: closeEdit,
  save,
} = useEditDialog<DeckForm>("Your changes to this deck haven't been saved and will be lost.")
const { errors, formError, check, showRefusal, clearErrors, control } = useFormErrors({
  name: 'admin-deck-name',
  artist: 'admin-deck-artist',
  purchase_url: 'admin-deck-purchase-url',
  deck_system_id: 'admin-deck-system',
  additional_cards: 'admin-deck-additional-cards',
  card_aspect_w: 'admin-deck-aspect-w',
  card_aspect_h: 'admin-deck-aspect-h',
})

const {
  search,
  sortKey,
  sortDir,
  rows: visibleDecks,
  toggleSort,
} = useDataTable(() => decks.rows, {
  searchText: (d) => `${d.name} ${d.artist} ${d.deck_id}`,
  sortAccessors: {
    deck_id: (d) => d.deck_id,
    name: (d) => d.name,
    artist: (d) => d.artist,
    total_cards: (d) => d.system_total_cards + d.additional_cards,
  },
  initialSort: 'deck_id',
})

const deckSystemOptions = computed(() =>
  deckSystems.rows.map((sys) => ({
    value: sys.deck_system_id,
    label: `${sys.name} — ${sys.total_cards} cards`,
  })),
)

function emptyDeck(): DeckForm {
  const system = deckSystems.rows.find((s) => s.short_name === 'RWS') ?? deckSystems.rows.at(0)
  return {
    name: '',
    artist: '',
    purchase_url: '',
    deck_system_id: system?.deck_system_id ?? null,
    additional_cards: 0,
    card_aspect_w: 5,
    card_aspect_h: 8.6,
  }
}

/** Both lists: a deck moves from one to the other, or leaves the one it is in. */
async function reloadDecks(): Promise<void> {
  await Promise.all([decks.load(), pendingDecks.load()])
}

function openAdd() {
  editedDeck.value = null
  clearErrors()
  openDialog(emptyDeck())
}

function openEdit(deck: Deck) {
  editedDeck.value = deck
  clearErrors()
  openDialog({
    name: deck.name,
    artist: deck.artist,
    purchase_url: deck.purchase_url,
    deck_system_id: deck.deck_system_id,
    additional_cards: deck.additional_cards,
    card_aspect_w: deck.card_aspect_w,
    card_aspect_h: deck.card_aspect_h,
  })
}

async function saveDeck() {
  const edited = editedDeck.value
  await save(async (form) => {
    const complete = check({
      name: !form.name.trim() && 'Enter a name for the deck.',
      deck_system_id: form.deck_system_id === null && 'Choose a deck system.',
    })
    if (!complete) {
      return false
    }
    const result = edited
      ? await api.sendResult(
          'PATCH',
          endpoints.admin.decks.byId(edited.deck_id),
          form,
          'Deck updated.',
        )
      : await api.sendResult('POST', endpoints.admin.decks.create, form, 'Deck created.')
    if (!result.ok) {
      showRefusal(result)
      return false
    }
    void reloadDecks()
    return true
  })
}

async function deleteDeck(deck: Deck) {
  const ok = await confirm({
    title: 'Delete deck',
    message: `Delete "${deck.name}"? This also deletes every special card for this deck and cannot be undone.`,
    confirmLabel: 'Delete',
    danger: true,
  })
  if (!ok) {
    return
  }
  await run(deck.deck_id, async () => {
    if (await api.del(endpoints.admin.decks.byId(deck.deck_id), 'Deck deleted.')) {
      await reloadDecks()
    }
  })
}

function approveDeck(deck: Deck): Promise<void> {
  return run(deck.deck_id, async () => {
    if (await api.post(endpoints.admin.decks.approve(deck.deck_id), {}, 'Deck approved.')) {
      await reloadDecks()
    }
  })
}

function toggleUsable(deck: Deck): Promise<void> {
  const newUsable = !deck.usable
  return run(deck.deck_id, async () => {
    const changed = await api.patch(
      endpoints.admin.decks.byId(deck.deck_id),
      { usable: newUsable },
      newUsable ? 'Deck marked usable.' : 'Deck marked unusable.',
    )
    if (changed) {
      await decks.load()
    }
  })
}

function systemName(id: number): string {
  const sys = deckSystems.rows.find((s) => s.deck_system_id === id)
  return sys ? sys.short_name : '—'
}

function systemFullName(id: number): string {
  const sys = deckSystems.rows.find((s) => s.deck_system_id === id)
  return sys ? sys.name : ''
}

onMounted(() => {
  void deckSystems.load()
  void reloadDecks()
})
</script>

<template>
  <AdminListPage
    title="Manage Decks"
    subtitle="Add, edit, or remove tarot decks."
    :list="decks"
    :alongside="[pendingDecks, deckSystems]"
  >
    <template #actions>
      <button
        type="button"
        class="button is-link"
        :class="{ 'is-loading': progress !== null }"
        :disabled="progress !== null || !decks.loaded"
        @click="generateAll(decks.rows)"
      >
        <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['images']" /></span>
        <span>Generate All Web Images</span>
      </button>
      <button type="button" class="button is-primary" @click="openAdd">
        <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['plus']" /></span>
        <span>Add Deck</span>
      </button>
    </template>

    <p v-if="progress" class="myst-callout" role="status">
      Making web images: {{ progress.done }} of {{ progress.total }} decks done. Keep this tab open
      until it finishes.
    </p>

    <!-- Submitted (Pending) Decks -->
    <div v-if="pendingDecks.rows.length > 0" class="mb-6">
      <h2 class="title is-4">
        Submitted Decks <span class="tag is-warning ml-2">{{ pendingDecks.rows.length }}</span>
      </h2>
      <p class="subtitle is-6">Decks submitted by users, awaiting approval.</p>
      <div class="settings-panel">
        <div class="table-container">
          <table class="table is-fullwidth is-hoverable is-striped">
            <thead>
              <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Artist</th>
                <th>System</th>
                <th>Submitted By</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="deck in pendingDecks.rows" :key="deck.deck_id">
                <td>{{ deck.deck_id }}</td>
                <td>{{ deck.name }}</td>
                <td>{{ deck.artist }}</td>
                <td>{{ deck.system_short_name || systemName(deck.deck_system_id) }}</td>
                <td>{{ deck.submitted_by ?? '—' }}</td>
                <td>
                  <div class="row-actions">
                    <IconButton
                      :icon="byPrefixAndName.fas['check']"
                      label="Approve"
                      intent="success"
                      :loading="isBusy(deck.deck_id)"
                      @click="approveDeck(deck)"
                    />
                    <IconButton
                      :icon="byPrefixAndName.fas['pen-to-square']"
                      label="Edit"
                      @click="openEdit(deck)"
                    />
                    <IconButton
                      :icon="byPrefixAndName.fas['trash']"
                      label="Delete"
                      intent="danger"
                      :disabled="isBusy(deck.deck_id)"
                      @click="deleteDeck(deck)"
                    />
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Approved Decks -->
    <h2 class="title is-4">Approved Decks</h2>

    <AdminSearchField v-model="search" placeholder="Search decks by name, artist, or ID..." />

    <div class="settings-panel">
      <div class="table-container">
        <table class="table is-fullwidth is-hoverable is-striped">
          <thead>
            <tr>
              <SortableTh
                label="ID"
                sort-key="deck_id"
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
              <SortableTh
                label="Artist"
                sort-key="artist"
                :active-key="sortKey"
                :dir="sortDir"
                @sort="toggleSort"
              />
              <th>System</th>
              <SortableTh
                label="Cards"
                sort-key="total_cards"
                :active-key="sortKey"
                :dir="sortDir"
                @sort="toggleSort"
              />
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="deck in visibleDecks" :key="deck.deck_id">
              <td>{{ deck.deck_id }}</td>
              <td>{{ deck.name }}</td>
              <td>{{ deck.artist }}</td>
              <td>
                <Tooltip :text="systemFullName(deck.deck_system_id)">
                  <span class="data-chip">{{
                    deck.system_short_name || systemName(deck.deck_system_id)
                  }}</span>
                </Tooltip>
              </td>
              <td>
                {{ deck.system_total_cards
                }}{{ deck.additional_cards ? ' + ' + deck.additional_cards : '' }}
              </td>
              <td>
                <span v-if="deck.usable" class="status-tag is-on">Usable</span>
                <span v-else class="status-tag is-off">Not usable</span>
              </td>
              <td>
                <div class="row-actions">
                  <IconButton
                    :icon="
                      deck.usable ? byPrefixAndName.fas['eye-slash'] : byPrefixAndName.fas['eye']
                    "
                    :label="deck.usable ? 'Mark as not usable' : 'Mark as usable'"
                    :intent="deck.usable ? 'warning' : 'success'"
                    :loading="isBusy(deck.deck_id)"
                    @click="toggleUsable(deck)"
                  />
                  <IconButton
                    :icon="byPrefixAndName.fas['pen-to-square']"
                    label="Edit"
                    @click="openEdit(deck)"
                  />
                  <IconButton
                    :icon="byPrefixAndName.fas['images']"
                    label="Generate web images"
                    intent="gold"
                    :loading="isMakingImages(deck.deck_id)"
                    @click="runImages(deck.deck_id, () => generate(deck))"
                  />
                  <IconButton
                    :icon="byPrefixAndName.fas['trash']"
                    label="Delete"
                    intent="danger"
                    :disabled="isBusy(deck.deck_id)"
                    @click="deleteDeck(deck)"
                  />
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    <p v-if="decks.rows.length === 0" class="has-text-grey">
      No decks yet. Click "Add Deck" to create one.
    </p>
  </AdminListPage>

  <!-- Add/Edit Modal -->
  <BaseModal
    :active="deckForm !== null"
    :title="editedDeck ? `Edit Deck #${editedDeck.deck_id}` : 'Add Deck'"
    max-width="700px"
    @close="closeEdit"
  >
    <template v-if="deckForm">
      <div class="field">
        <label for="admin-deck-name" class="label">Name</label>
        <input v-bind="control('name')" v-model="deckForm.name" class="input" />
        <FieldError control="admin-deck-name" :message="errors.name" />
      </div>
      <div class="field">
        <label for="admin-deck-artist" class="label">Artist</label>
        <input v-bind="control('artist')" v-model="deckForm.artist" class="input" />
        <FieldError control="admin-deck-artist" :message="errors.artist" />
      </div>
      <div class="field">
        <label for="admin-deck-purchase-url" class="label">Purchase URL</label>
        <input v-bind="control('purchase_url')" v-model="deckForm.purchase_url" class="input" />
        <FieldError control="admin-deck-purchase-url" :message="errors.purchase_url" />
      </div>
      <div class="field">
        <label for="admin-deck-system" class="label">Deck System</label>
        <BaseSelect
          id="admin-deck-system"
          v-model="deckForm.deck_system_id"
          :options="deckSystemOptions"
          placeholder="Choose a deck system"
        />
        <FieldError control="admin-deck-system" :message="errors.deck_system_id" />
      </div>
      <div class="columns">
        <div class="column is-6">
          <div class="field">
            <label for="admin-deck-additional-cards" class="label">Additional Cards</label>
            <NumberField
              v-bind="control('additional_cards')"
              v-model="deckForm.additional_cards"
              :min="0"
              :max="MAX_CARDS"
            />
            <FieldError control="admin-deck-additional-cards" :message="errors.additional_cards" />
            <p class="help">Extra cards beyond the deck system's standard count.</p>
          </div>
        </div>
      </div>
      <div class="field">
        <span id="admin-deck-aspect" class="label"
          >Card Aspect Ratio
          <span class="has-text-grey is-size-7 has-text-weight-normal"
            >(width × height — any unit)</span
          ></span
        >
        <div
          class="is-flex is-align-items-center aspect-fields"
          role="group"
          aria-labelledby="admin-deck-aspect"
        >
          <NumberField
            v-bind="control('card_aspect_w')"
            v-model="deckForm.card_aspect_w"
            :min="0.1"
            :step="0.1"
            aria-label="Width"
          />
          <span aria-hidden="true">×</span>
          <NumberField
            v-bind="control('card_aspect_h')"
            v-model="deckForm.card_aspect_h"
            :min="0.1"
            :step="0.1"
            aria-label="Height"
          />
        </div>
        <FieldError control="admin-deck-aspect-w" :message="errors.card_aspect_w" />
        <FieldError control="admin-deck-aspect-h" :message="errors.card_aspect_h" />
        <p class="help">Controls the card slot shape — only the ratio matters.</p>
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
        @click="saveDeck"
      >
        <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['floppy-disk']" /></span>
        <span>{{ editedDeck ? 'Save' : 'Create' }}</span>
      </button>
    </template>
  </BaseModal>
</template>

<style scoped>
.aspect-fields {
  gap: 0.5rem;
}
</style>
