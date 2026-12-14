import { createRouter, createWebHistory } from 'vue-router'
import { useConfirm } from '@/composables/useConfirm'
import { useToasts } from '@/composables/useToasts'
import { useUser } from '@/composables/useUser'
import { reloadInto } from '@/utils/pageReload'
import { applyRouteSeo } from '@/utils/seo'
import { routes } from './routes'

const BASE_TITLE = 'TarotGen.io Tarot Generator'

/**
 * Minimum interval (ms) between auth revalidation checks to avoid hammering
 * the server on rapid navigation.
 */
const AUTH_CHECK_INTERVAL = 60_000 // 1 minute
/** How soon to ask again when the server couldn't say whether the session holds. */
const AUTH_RETRY_INTERVAL = 10_000
let nextAuthCheck = 0

/** Call after an external auth check (e.g. app boot fetchMe) to avoid duplicate checks. */
export function markAuthChecked(): void {
  nextAuthCheck = Date.now() + AUTH_CHECK_INTERVAL
}

const router = createRouter({
  history: createWebHistory(),
  // Its replacement (ScrollRestoration, vue-router/experimental) is still
  // experimental and would also change Back from "top" to "where you were",
  // which is a product choice, so the deprecated hook stays until that is made.
  // eslint-disable-next-line @typescript-eslint/no-deprecated
  scrollBehavior() {
    return { top: 0 }
  },
  routes,
})

router.afterEach((to, from, failure) => {
  // A navigation a page stopped (unsaved changes kept it) never arrived: the
  // title and meta stay the page's own.
  if (failure) {
    return
  }

  // A question the last page asked ("Delete this spread?") goes with it: left
  // open over the next page, its answer would still act.
  if (to.path !== from.path) {
    useConfirm().settle(false)
  }

  const pageTitle = to.meta.title as string | undefined
  document.title = pageTitle ? `${pageTitle} | ${BASE_TITLE}` : BASE_TITLE

  // Keep description, canonical and robots tags in sync with the route, so
  // crawlers (and Google's rendered index) don't see the homepage meta on
  // every page. Reading pages are also server-noindexed via og.php.
  applyRouteSeo(
    { description: to.meta.description as string | undefined, noindex: to.meta.noindex === true },
    to.path,
  )
})

// A page's code that couldn't be fetched (a deploy replaced the files this tab
// knows, or the connection dropped) would leave the link doing nothing.
router.onError(async (error: unknown, to, from) => {
  // The first page of all is startup's to report: nothing is on screen yet.
  if (from.matched.length === 0) {
    return
  }
  if (!(await reloadInto(to.fullPath))) {
    useToasts().error("Couldn't load that page. Check your connection and try again.", {
      detail: error,
    })
  }
})

router.beforeEach(async (to) => {
  const { currentUser, isLoggedIn, fetchMe } = useUser()

  // Revalidate the session against the server when the user appears logged in
  // and we haven't checked recently. This prevents stale UI after session expiry.
  if (isLoggedIn.value && Date.now() > nextAuthCheck) {
    const answered = await fetchMe()
    nextAuthCheck = Date.now() + (answered ? AUTH_CHECK_INTERVAL : AUTH_RETRY_INTERVAL)
  }

  // Admin pages require an authenticated account with the is_admin flag.
  if (to.meta.admin && !currentUser.value?.is_admin) {
    return isLoggedIn.value ? { name: 'home' } : { name: 'login', query: { redirect: to.fullPath } }
  }

  // Logged-in users shouldn't see the register/login screens.
  if (to.meta.userGuest && isLoggedIn.value) {
    return { name: 'home' }
  }

  // Account pages require a logged-in user.
  if (to.meta.userOnly && !isLoggedIn.value) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }
})

export default router
