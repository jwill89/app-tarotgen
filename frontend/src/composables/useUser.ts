import { ref, computed, watch } from 'vue'
import { session } from '@/utils/storage'
import { STORAGE_KEYS } from '@/constants'
import { apiRequest, fieldErrors, sendJson } from './apiClient'
import { endpoints } from '@/api/endpoints'
import type { User } from '@/types'

const USER_KEY = STORAGE_KEYS.currentUser

// Seed from session storage so nav/guards reflect the logged-in user instantly
// on reload, before the async /me revalidation completes.
const currentUser = ref<User | null>(session.get<User | null>(USER_KEY, null))

// Mirror changes back to session storage.
watch(
  currentUser,
  (val) => {
    if (val) {
      session.set(USER_KEY, val)
    } else {
      session.remove(USER_KEY)
    }
  },
  { deep: true },
)

/**
 * Run `forget` whenever the tab's account changes: signed out, expired, or
 * signed in as someone else. For state kept for the tab's life that belongs to
 * one reader (their spreads, their favorites), which the next must never see.
 */
export function onAccountChange(forget: () => void): void {
  watch(() => currentUser.value?.user_id, forget, { flush: 'sync' })
}

/** Long enough for a slow phone, short enough that a page never waits on it for good. */
const SESSION_CHECK_TIMEOUT = 8_000

/**
 * Counts session checks, sign-ins and sign-outs, so a check's answer counts only
 * while it is the latest word: one begun before a sign-in can't undo it.
 */
let sessionTurn = 0

export interface RegisterResult {
  ok: boolean
  errors?: string[]
  message?: string
  /** Present only in non-production when SMTP is unconfigured. */
  activationLink?: string
}

interface MeResponse {
  user?: User | null
}
interface RegisterResponse {
  message?: string
  activation_link?: string
}
interface MessageResponse {
  message?: string
}
interface ForgotResponse {
  message?: string
  reset_link?: string
}
interface LoginResponse {
  user?: User | null
}

export function useUser() {
  const isLoggedIn = computed(() => currentUser.value !== null)

  /**
   * Revalidate the session against the server. Only its own answer, the user or
   * "not signed in", changes who the tab believes is signed in: an outage or a
   * dropped connection says nothing about the session.
   *
   * @returns Whether the server answered.
   */
  async function fetchMe(): Promise<boolean> {
    const turn = ++sessionTurn
    const res = await apiRequest<MeResponse | null>(endpoints.auth.me, {
      signal: AbortSignal.timeout(SESSION_CHECK_TIMEOUT),
    })
    const answered = res.ok ? res.data !== null : res.status === 401
    if (answered && turn === sessionTurn) {
      currentUser.value = res.ok ? (res.data?.user ?? null) : null
    }
    return answered
  }

  /**
   * Whether the reader this tab takes for signed in no longer is: asked after a
   * refusal, because the server can only say that the thing isn't theirs.
   */
  async function sessionEnded(): Promise<boolean> {
    if (!isLoggedIn.value) {
      return false
    }
    await fetchMe()
    return !isLoggedIn.value
  }

  async function register(email: string, displayName: string): Promise<RegisterResult> {
    const res = await apiRequest<RegisterResponse>(
      endpoints.auth.register,
      sendJson('POST', { email, display_name: displayName }),
      'Registration failed.',
    )

    if (res.ok) {
      return {
        ok: true,
        message: typeof res.data.message === 'string' ? res.data.message : undefined,
        activationLink:
          typeof res.data.activation_link === 'string' ? res.data.activation_link : undefined,
      }
    }

    // A failed validation lists each field the server refused; anything else
    // (a taken display name, a rate limit) is the one message.
    const errors = fieldErrors(res.data).map((error) => error.message)
    return { ok: false, errors: errors.length > 0 ? errors : [res.error] }
  }

  /**
   * Activate an account, with the password its owner just chose. `refused`: the
   * server turned the link down, so trying the same one again won't help.
   */
  async function activate(
    token: string,
    password: string,
  ): Promise<{ ok: boolean; message?: string; error?: string; refused?: boolean }> {
    const res = await apiRequest<MessageResponse>(
      endpoints.auth.activate,
      sendJson('POST', { token, password }),
      'Activation failed.',
    )
    return res.ok
      ? { ok: true, message: typeof res.data.message === 'string' ? res.data.message : undefined }
      : {
          ok: false,
          error: res.error,
          refused: fieldErrors(res.data).some((error) => error.location === 'body.token'),
        }
  }

  async function requestPasswordReset(
    email: string,
  ): Promise<{ ok: boolean; message?: string; resetLink?: string }> {
    const res = await apiRequest<ForgotResponse>(
      endpoints.auth.forgotPassword,
      sendJson('POST', { email }),
      'Request failed.',
    )
    return res.ok
      ? {
          ok: true,
          message: typeof res.data.message === 'string' ? res.data.message : undefined,
          resetLink: typeof res.data.reset_link === 'string' ? res.data.reset_link : undefined,
        }
      : { ok: false, message: res.error }
  }

  /** `removeOtherSignIns`: also remove the account's passkeys and unlink Google. */
  async function resetPassword(
    token: string,
    password: string,
    removeOtherSignIns = false,
  ): Promise<{ ok: boolean; message?: string; error?: string }> {
    const res = await apiRequest<MessageResponse>(
      endpoints.auth.resetPassword,
      sendJson('POST', { token, password, remove_other_sign_ins: removeOtherSignIns }),
      'Reset failed.',
    )
    if (res.ok && isLoggedIn.value) {
      // The reset ended every session of its account, which may be this one.
      await fetchMe()
    }
    return res.ok
      ? { ok: true, message: typeof res.data.message === 'string' ? res.data.message : undefined }
      : { ok: false, error: res.error }
  }

  async function login(
    email: string,
    password: string,
    rememberMe = false,
    turnstileToken = '',
  ): Promise<{ ok: boolean; error?: string }> {
    const res = await apiRequest<LoginResponse>(
      endpoints.auth.login,
      sendJson('POST', {
        email,
        password,
        remember_me: rememberMe,
        turnstile_token: turnstileToken,
      }),
      'Login failed.',
    )

    if (res.ok) {
      sessionTurn++
      currentUser.value = res.data.user ?? null
      return { ok: true }
    }
    return { ok: false, error: res.error }
  }

  /** Take the user a sign-in or an account change answered with. */
  function setUser(user: User): void {
    sessionTurn++
    currentUser.value = user
  }

  /**
   * End the session. The tab signs out only once the server has: while the
   * cookie still works, the next person at this browser is signed in with it.
   * An already expired session counts as ended.
   */
  async function logout(): Promise<{ ok: boolean; error?: string }> {
    const res = await apiRequest(
      endpoints.auth.logout,
      { method: 'POST' },
      "Couldn't sign you out. Please try again.",
    )
    if (!res.ok && res.status !== 401) {
      return { ok: false, error: res.error }
    }
    sessionTurn++
    currentUser.value = null
    return { ok: true }
  }

  return {
    currentUser,
    isLoggedIn,
    fetchMe,
    sessionEnded,
    register,
    activate,
    requestPasswordReset,
    resetPassword,
    login,
    setUser,
    logout,
  }
}
