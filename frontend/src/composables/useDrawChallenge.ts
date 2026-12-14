import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { fieldErrors, type ApiResult } from './apiClient'
import { useToasts } from './useToasts'
import { useUser } from './useUser'

type Refusal = Extract<ApiResult<unknown>, { ok: false }>

/**
 * Who is drawing, for a page that makes a reading. A signed-out visitor passes a
 * Turnstile challenge first, where the site has Turnstile on; a signed-in reader
 * never sees one.
 *
 * A session can end while the page is open, and only the server knows: it then
 * asks for a challenge the page never showed. `explainRefusal` catches that, so
 * the challenge appears, and signing in from another tab puts the reader back
 * where they were with their choices kept.
 *
 * @param resetChallenge - Asks the page's `<TurnstileWidget>` for a fresh challenge.
 */
export function useDrawChallenge(resetChallenge: () => void) {
  const { isLoggedIn, fetchMe, sessionEnded } = useUser()
  const toasts = useToasts()

  const token = ref('')
  const enabled = ref(false)
  const pending = computed(() => !isLoggedIn.value && enabled.value && !token.value)

  const sessionLost = ref(false)

  /** sessionEnded(), remembered so coming back to the tab looks for a new sign-in. */
  async function checkSession(): Promise<boolean> {
    sessionLost.value = await sessionEnded()
    return sessionLost.value
  }

  /** Say why the server refused the draw, and get the page ready to try again. */
  async function explainRefusal(res: Refusal): Promise<void> {
    const wantsChallenge = fieldErrors(res.data).some((e) => e.location === 'body.turnstile_token')
    if (wantsChallenge && (await checkSession())) {
      toasts.error(
        "You've been signed out. Your choices are still here: log in from another tab and come back, or draw as a guest.",
        { detail: res, duration: 0 },
      )
      return
    }
    toasts.error(res.error, { detail: res })
    // The challenge token is single-use; reset so the visitor can try again.
    resetChallenge()
  }

  /** Say so when a signed-in reader's draw was saved as a guest's. */
  async function checkOwner(isOwner: boolean): Promise<void> {
    if (!isOwner && (await checkSession())) {
      toasts.warning("You'd been signed out, so this reading isn't saved to your account.")
    }
  }

  async function checkReturn(): Promise<void> {
    await fetchMe()
    if (isLoggedIn.value) {
      sessionLost.value = false
      toasts.success("You're signed in again.")
    }
  }

  function onFocus(): void {
    if (sessionLost.value) {
      void checkReturn()
    }
  }

  onMounted(() => {
    window.addEventListener('focus', onFocus)
  })
  onBeforeUnmount(() => {
    window.removeEventListener('focus', onFocus)
  })

  return { token, enabled, pending, explainRefusal, checkOwner }
}
