<script setup lang="ts">
/**
 * The frame every admin list page shares: the admin column width, the way back
 * (to the dashboard unless `back` says otherwise), the page header (with
 * optional actions beside the title), and what the page's lists are doing:
 * loading, or failed with a button that tries again. The page itself fills the
 * default slot (search, tables, empty states), which waits for `list`, so its
 * empty state only ever means there is nothing.
 *
 *   <AdminListPage title="Manage Users" subtitle="…" :list="users">
 *     <template #actions><button …>Add</button></template>
 *     <AdminSearchField v-model="search" placeholder="Search…" />
 *     <div class="settings-panel">…</div>
 *   </AdminListPage>
 */
import { computed } from 'vue'
import { byPrefixAndName } from '@/fontawesome'
import type { RouteLocationRaw } from 'vue-router'
import LoadFailed from '@/components/LoadFailed.vue'
import PageHeader from '@/components/PageHeader.vue'
import { failureOf, type AdminList } from '@/composables/useAdminList'
import { useReturnTo } from '@/composables/useReturnTo'

/** A list whatever it holds: this page only shows how loading it went. */
type AnyList = Pick<AdminList, 'name' | 'loaded' | 'loading' | 'failure'> & {
  load: () => Promise<boolean>
}

const props = withDefaults(
  defineProps<{
    title: string
    subtitle?: string
    /**
     * The link back: where to, and its label. `returning` is for a page opened
     * from `to` (an editor from its list): a click leaves it the way the admin
     * came (useReturnTo) rather than stacking `to` again. The link keeps its
     * href either way, so it still opens in a new tab.
     */
    back?: { to: RouteLocationRaw; label: string; returning?: boolean }
    /** The list the page shows; the default slot waits until it has loaded once. */
    list?: AnyList
    /** Other lists the page uses (a count, a picker's options): it only says when one fails. */
    alongside?: AnyList[]
  }>(),
  {
    subtitle: undefined,
    list: undefined,
    alongside: () => [],
    back: () => ({ to: { name: 'admin-dashboard' }, label: 'Back to Dashboard' }),
  },
)

const returnTo = useReturnTo()

const lists = computed(() => (props.list ? [props.list, ...props.alongside] : props.alongside))
const failure = computed(() => failureOf(lists.value))
const retrying = computed(() => lists.value.some((list) => list.failure !== null && list.loading))

function retry(): void {
  for (const list of lists.value) {
    if (list.failure !== null) {
      void list.load()
    }
  }
}

function follow(event: MouseEvent, navigate: (e?: MouseEvent) => unknown): void {
  const plainClick =
    event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey
  if (props.back.returning === true && plainClick) {
    event.preventDefault()
    returnTo(props.back.to)
  } else {
    // RouterLink's own handling, which leaves a modified click to the browser.
    void navigate(event)
  }
}
</script>

<template>
  <section class="section">
    <div class="container">
      <div class="columns is-centered">
        <div class="column is-11-desktop is-12-tablet">
          <router-link v-slot="{ href, navigate }" :to="back.to" custom>
            <a :href="href" class="button is-small is-ghost mb-4" @click="follow($event, navigate)">
              <span class="icon"
                ><FontAwesomeIcon :icon="byPrefixAndName.fas['arrow-left']"
              /></span>
              <span>{{ back.label }}</span>
            </a>
          </router-link>

          <PageHeader :title="title" :subtitle="subtitle">
            <!-- Only when there are actions: PageHeader drops its actions box otherwise. -->
            <template v-if="$slots.actions" #default><slot name="actions" /></template>
          </PageHeader>

          <LoadFailed
            v-if="failure !== null"
            :message="failure"
            :loading="retrying"
            @retry="retry"
          />
          <p v-else-if="list && !list.loaded" class="has-text-grey">
            <span class="icon"
              ><FontAwesomeIcon :icon="byPrefixAndName.fas['spinner']" spin
            /></span>
            <span>Loading {{ list.name }}…</span>
          </p>

          <slot v-if="!list || list.loaded" />
        </div>
      </div>
    </div>
  </section>
</template>
