import { createApp, type App } from 'vue'
import type { Router } from 'vue-router'
import StartFailed from '@/components/StartFailed.vue'
import { useToasts } from '@/composables/useToasts'
import { useUser } from '@/composables/useUser'
import { markAuthChecked } from '@/router'
import { reloadInto } from '@/utils/pageReload'

const PAGE_ERROR = "Something went wrong on this page. Reload it if it isn't working."

/**
 * The app's handler for an error no component caught: logged, and said once, so
 * a part of the page that stopped working doesn't just look broken.
 */
export function reportError(error: unknown, _instance: unknown, info: string): void {
  const { toasts, error: toastError } = useToasts()
  if (toasts.value.some((toast) => toast.message === PAGE_ERROR)) {
    console.error(`[app] Unhandled error during ${info}:`, error)
    return
  }
  toastError(PAGE_ERROR, { detail: { during: info, error } })
}

/** Fade out and remove the index.html boot loader once something is on screen. */
function hideBootLoader(): void {
  const el = document.getElementById('app-loading')
  if (!el) {
    return
  }
  el.classList.add('is-hiding')
  el.addEventListener('transitionend', () => el.remove(), { once: true })
  // Fallback in case the transition is skipped (e.g. reduced-motion / no repaint).
  setTimeout(() => el.remove(), 600)
}

/**
 * Check the session, then open the page the address names and put the app on
 * screen, or say that it couldn't start.
 *
 * The user is remembered per tab, so a new tab knows nobody until the server
 * answers. Pages whose guard asks who is signed in wait for that answer; the
 * rest don't, since it changes only the navbar there and would hold the loading
 * screen for a round trip.
 */
export async function start(app: App, router: Router): Promise<void> {
  const { currentUser, fetchMe } = useUser()
  const address = window.location.pathname + window.location.search
  const guarded = router
    .resolve(address)
    .matched.some(({ meta }) => meta.admin || meta.userOnly || meta.userGuest)

  // Marked up front, not on settle: the request is in flight, so the router's
  // own revalidation should treat the session as freshly checked and not fire a
  // duplicate /me during the initial navigation.
  markAuthChecked()
  const checked = fetchMe()
  if (guarded && !(await checked) && currentUser.value === null && !(await fetchMe())) {
    useToasts().error("Couldn't check whether you're signed in. Reload the page to try again.", {
      duration: 0,
    })
  }

  // Installing the router starts the first navigation, guards included, so it
  // comes after the answer they need.
  app.use(router)
  try {
    // Wait for the first page's lazily loaded component, so the app shell and the
    // page paint together rather than the navbar flashing in ahead of the content.
    await router.isReady()
  } catch (error) {
    console.error('[app] The first page could not be loaded:', error)
    if (!(await reloadInto(address))) {
      createApp(StartFailed).mount('#app')
      hideBootLoader()
    }
    return
  }
  app.mount('#app')
  hideBootLoader()
}
