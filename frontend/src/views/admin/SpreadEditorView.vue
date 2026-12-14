<script setup lang="ts">
/**
 * Add a spread (/admin/spreads/new) or edit one (/admin/spreads/:id/edit), on a
 * page of its own: the editor is in the URL, and Save, Cancel and the link back
 * all return to the list the way the admin came (useReturnTo).
 */
import { byPrefixAndName } from '@/fontawesome'
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useAdminApi, type ApiResult } from '@/composables/useApi'
import { useAdminSpreads } from '@/composables/useAdminSpreads'
import { useReturnTo } from '@/composables/useReturnTo'
import { endpoints } from '@/api/endpoints'
import AdminListPage from '@/components/admin/AdminListPage.vue'
import SpreadEditor from '@/components/admin/SpreadEditor.vue'
import LoadFailed from '@/components/LoadFailed.vue'
import type { Spread, SpreadPosition } from '@/types'

const LIST = { name: 'admin-spreads' }
const BACK = { to: LIST, label: 'Back to Spreads', returning: true }

const route = useRoute()
const api = useAdminApi()
const returnTo = useReturnTo()
const { categories } = useAdminSpreads()

/**
 * The id in the URL; none when adding a spread. Read once: no link leads from
 * one editor to another, so the page is never reused for a different spread.
 */
const id = typeof route.params.id === 'string' ? route.params.id : null
/** The spread being edited, once loaded; null when adding one. */
const spread = ref<Spread | null>(null)
const state = ref<'loading' | 'ready' | 'missing' | 'failed'>(id === null ? 'ready' : 'loading')
const loadError = ref('')
const loading = ref(false)

const title = computed(() => {
  if (id === null) {
    return 'Add Spread'
  }
  return state.value === 'missing' ? 'Spread Not Found' : 'Edit Spread'
})

async function loadSpread(spreadId: string): Promise<void> {
  // Only a whole number names a spread; anything else can't be one.
  if (!/^\d+$/.test(spreadId)) {
    state.value = 'missing'
    return
  }
  loading.value = true
  try {
    const result = await api.getResult<Spread>(endpoints.admin.spreads.byId(spreadId))
    if (result.ok) {
      spread.value = result.data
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

function save(payload: {
  name: string
  description: string
  card_count: number
  positions: SpreadPosition[]
  category_id?: number
}): Promise<ApiResult<Spread>> {
  return spread.value
    ? api.sendResult<Spread>(
        'PUT',
        endpoints.admin.spreads.byId(spread.value.spread_id),
        payload,
        'Spread updated.',
      )
    : api.sendResult<Spread>('POST', endpoints.admin.spreads.list, payload, 'Spread created.')
}

onMounted(() => {
  void categories.load()
  if (id !== null) {
    void loadSpread(id)
  }
})
</script>

<template>
  <AdminListPage :title="title" :back="BACK" :alongside="[categories]">
    <p v-if="state === 'loading'" class="has-text-grey">
      <span class="icon"><FontAwesomeIcon :icon="byPrefixAndName.fas['spinner']" spin /></span>
      <span>Loading the spread…</span>
    </p>

    <div v-else-if="state === 'missing'" class="settings-panel">
      <p>There is no spread #{{ id }}. It may have been deleted.</p>
    </div>

    <LoadFailed
      v-else-if="state === 'failed' && id !== null"
      :message="`Couldn't load the spread. ${loadError}`"
      :loading="loading"
      @retry="loadSpread(id)"
    />

    <div v-else class="settings-panel">
      <SpreadEditor
        :spread="spread"
        :save="save"
        :categories="categories.rows"
        @saved="returnTo(LIST)"
        @cancel="returnTo(LIST)"
      />
    </div>
  </AdminListPage>
</template>
