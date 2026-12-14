import { computed } from 'vue'
import { useRoute, useRouter, type LocationQueryRaw } from 'vue-router'
import { endpoints } from '@/api/endpoints'

/**
 * Where a visitor goes once signed in: the page that sent them to log in, kept
 * in `?redirect=` through everything on the way (switching between Log In and
 * Create an Account, and Google's round trip), else home.
 */
export function useSignInReturn() {
  const route = useRoute()
  const router = useRouter()

  const redirect = computed(() =>
    typeof route.query.redirect === 'string' ? route.query.redirect : null,
  )

  /** The query that carries the page along in a link to the other form. */
  const returnQuery = computed<LocationQueryRaw>(() =>
    redirect.value === null ? {} : { redirect: redirect.value },
  )

  function goOn(): void {
    void router.push(redirect.value ?? { name: 'home' })
  }

  function continueWithGoogle(intent: 'login' | 'register'): void {
    const query = new URLSearchParams({ intent })
    if (redirect.value !== null) {
      query.set('redirect', redirect.value)
    }
    window.location.href = `/api${endpoints.authGoogle.start}?${query.toString()}`
  }

  /** What Google's round trip came back to say, taken out of the address so a reload doesn't repeat it. */
  function takeGoogleAnswer(): { error: string; success: string } {
    const said = (key: string) => {
      const value = route.query[key]
      return typeof value === 'string' ? value : ''
    }
    const answer = { error: said('oauth_error'), success: said('oauth_success') }
    if (answer.error !== '' || answer.success !== '') {
      void router.replace({ ...route, query: returnQuery.value })
    }
    return answer
  }

  return { returnQuery, goOn, continueWithGoogle, takeGoogleAnswer }
}
