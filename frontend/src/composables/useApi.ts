import { useUser } from './useUser'
import { useToasts } from './useToasts'
import { useRouter } from 'vue-router'
import { apiRequest, type ApiResult } from './apiClient'

// Re-export the framework-free client, so '@/composables/useApi' also serves
// apiFetch, apiRequest, readApiError, types, …
export * from './apiClient'

const JSON_HEADERS = { 'Content-Type': 'application/json' }

/** Shown when an expired session sends the reader to the login page. */
export const SESSION_ENDED = 'Your session has ended. Please sign in again.'

/** Shown when a save or another change is refused because the session has expired. */
const SESSION_ENDED_ON_CHANGE =
  'Your session has ended. Sign in again in another tab, then try again.'

/**
 * A change's result with a 401 reworded for someone with work on the page: the
 * browser shares its session between tabs, so signing in from another one lets
 * the same form be sent again, where a trip to the login page would empty it.
 */
export function explainSessionEnd<T>(result: ApiResult<T>): ApiResult<T> {
  return !result.ok && result.status === 401
    ? { ...result, error: SESSION_ENDED_ON_CHANGE }
    : result
}

/**
 * Composable for admin API calls: toasts the server's message when one fails,
 * and a success message when one is given. An expired session (401) on a read
 * goes to the login page, which returns here after; on a change it stays on the
 * page, so nothing typed is lost. All paths are relative to `/api/admin`.
 */
export function useAdminApi() {
  const { currentUser } = useUser()
  const { error: toastError, success: toastSuccess, warning: toastWarning } = useToasts()
  const router = useRouter()

  function goToLogin(): void {
    // A page loads several things at once, and one notice covers them all.
    if (currentUser.value !== null) {
      toastWarning(SESSION_ENDED)
    }
    currentUser.value = null
    void router.push({
      name: 'login',
      query: { redirect: router.currentRoute.value.fullPath },
    })
  }

  async function requestResult<T>(
    path: string,
    options: RequestInit = {},
    successMessage?: string,
    { quiet = false }: { quiet?: boolean } = {},
  ): Promise<ApiResult<T>> {
    const sent = await apiRequest<T>('/admin' + path, { headers: JSON_HEADERS, ...options })
    const isRead = options.method === undefined
    const res = isRead ? sent : explainSessionEnd(sent)

    if (!res.ok) {
      if (res.status === 401 && isRead) {
        goToLogin()
      } else if (!quiet) {
        // Surface the server's message (or the transport error) so admins see
        // why an action failed; log the body/status for post-mortem.
        toastError(res.error, { detail: { status: res.status, body: res.data } })
      }
      return res
    }

    if (successMessage) {
      toastSuccess(successMessage)
    }
    return res
  }

  async function request<T>(
    path: string,
    options: RequestInit = {},
    successMessage?: string,
  ): Promise<T | null> {
    const res = await requestResult<T>(path, options, successMessage)
    return res.ok ? res.data : null
  }

  function get<T>(path: string) {
    return request<T>(path)
  }

  /**
   * A GET for a page that shows its own failure (a "not found" state, a list
   * that didn't load): the whole result, status and message included, with
   * nothing toasted. A 401 still goes to the login page.
   */
  function getResult<T>(path: string): Promise<ApiResult<T>> {
    return requestResult<T>(path, {}, undefined, { quiet: true })
  }

  /**
   * A change sent by a form that shows its own failure, beside its fields: the
   * whole result, with only a success toasted.
   */
  function sendResult<T>(
    method: 'POST' | 'PUT' | 'PATCH',
    path: string,
    data: unknown,
    successMessage?: string,
  ): Promise<ApiResult<T>> {
    return requestResult<T>(path, { method, body: JSON.stringify(data) }, successMessage, {
      quiet: true,
    })
  }

  function post<T>(path: string, data: unknown, successMessage?: string) {
    return request<T>(path, { method: 'POST', body: JSON.stringify(data) }, successMessage)
  }

  function put<T>(path: string, data: unknown, successMessage?: string) {
    return request<T>(path, { method: 'PUT', body: JSON.stringify(data) }, successMessage)
  }

  function patch<T>(path: string, data: unknown, successMessage?: string) {
    return request<T>(path, { method: 'PATCH', body: JSON.stringify(data) }, successMessage)
  }

  // A successful DELETE may answer 204 No Content (no body) or 200 with a small
  // JSON summary (e.g. { deleted: N }). Return the body when there is one,
  // otherwise `true`, so callers can reliably gate a refresh on the result — a
  // 204 is a success, not the falsy `null` that a failure returns. So is a 404,
  // for the same reason: someone else deleted it first, and a row kept for it
  // could never be taken off the list. The server's message still says why.
  async function del<T = unknown>(path: string, successMessage?: string): Promise<T | null> {
    const res = await requestResult<T>(path, { method: 'DELETE' }, successMessage)
    if (!res.ok) {
      return res.status === 404 ? (true as T) : null
    }
    return (res.data ?? true) as T
  }

  return { get, getResult, sendResult, post, put, patch, del }
}
