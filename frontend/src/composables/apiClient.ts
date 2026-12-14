/**
 * Framework-free API client core. No Vue/router/toast imports, so it can be used
 * by any composable (incl. useUser) without creating an import cycle. The
 * Vue-aware `useAdminApi` lives in useApi.ts and builds on these.
 */
import type { ProblemDetails, ProblemFieldError } from '@/types'

/** Shown for transport-level failures (fetch rejected: offline, DNS, CORS, …). */
export const NETWORK_ERROR_MESSAGE = 'Network error. Please check your connection and try again.'

/** Shown when the server said it went well but what it sent can't be read: cut off, or not JSON. */
const UNREADABLE_MESSAGE = "The server's answer couldn't be read. Please try again."

/**
 * How long a request may take, answer included, before it counts as failed. A
 * connection that goes quiet can otherwise keep a page waiting for good. A
 * change gets longer: the server may be at work on it, as when it makes a
 * deck's images, and giving up says nothing of whether it was made.
 */
const READ_LIMIT_MS = 60_000
const CHANGE_LIMIT_MS = 180_000

/** Whether an already-parsed body is one of the API's problem details bodies. */
function isProblem(body: unknown): body is ProblemDetails {
  return (
    typeof body === 'object' &&
    body !== null &&
    typeof (body as { detail?: unknown }).detail === 'string'
  )
}

/**
 * Pull the message a user reads out of an already-parsed response body: every
 * API error is RFC 9457 problem details, which says why in `detail`. Falls back
 * when there is none (an empty or non-JSON body).
 */
function messageFromBody(body: unknown, fallback: string): string {
  return isProblem(body) && body.detail.trim() !== '' ? body.detail : fallback
}

/**
 * The fields a failed validation (422) refused, from its problem body's
 * `errors`: each with the message to show beside it and where it was sent
 * (`body.email`). Empty when the body lists none.
 *
 * @param body - A failed {@link ApiResult}'s `data`.
 */
export function fieldErrors(body: unknown): ProblemFieldError[] {
  if (!isProblem(body) || !Array.isArray(body.errors)) {
    return []
  }
  return body.errors.filter(
    (error): error is ProblemFieldError =>
      typeof (error as Partial<ProblemFieldError> | null)?.message === 'string' &&
      typeof (error as Partial<ProblemFieldError> | null)?.location === 'string',
  )
}

/**
 * Pull a human-readable message out of a failed `Response`. Kept for callers
 * that only hold the raw response; internally it defers to {@link messageFromBody}.
 */
export async function readApiError(res: Response, fallback: string): Promise<string> {
  try {
    return messageFromBody(await res.clone().json(), fallback)
  } catch {
    // Non-JSON or empty body — use the fallback.
    return fallback
  }
}

/**
 * Result of an API call. Unlike {@link apiFetch}, this preserves *why* a call
 * failed — the HTTP status, the server's message (the problem's `detail`), the
 * parsed body (so callers can read a validation's field errors with
 * {@link fieldErrors}, or a problem's own members), and whether the failure was
 * a transport error vs. an error response.
 */
export type ApiResult<T> =
  // `headers` carries metadata such as X-Total-Count on paged lists (optional
  // because hand-rolled test doubles of Response omit it).
  | { ok: true; status: number; data: T; headers?: Headers }
  | { ok: false; status: number; data: unknown; error: string; networkError: boolean }

/**
 * True when the response provably carries no body — a `204 No Content`, a `205`,
 * or an explicit `Content-Length: 0`. Used to avoid calling `res.json()` (which
 * throws on an empty body) for the DELETE/PATCH endpoints that answer 204.
 */
function hasNoBody(res: Response): boolean {
  if (res.status === 204 || res.status === 205) {
    return true
  }
  // `headers` may be absent on hand-rolled test doubles; guard defensively.
  const headers = res.headers as Headers | undefined
  return headers?.get('content-length') === '0'
}

/** Parse a JSON body, returning `undefined` when it can't be read: empty, not JSON, or cut off. */
async function readJson(res: Response): Promise<unknown> {
  try {
    return await res.json()
  } catch {
    return undefined
  }
}

/**
 * Core fetch wrapper. Always resolves (never throws): a rejected fetch becomes a
 * `networkError` failure, as does one that takes too long or whose answer can't
 * be read; an error status becomes a failure carrying the server's message, and
 * a 2xx becomes a success carrying the parsed JSON body (or `null` for a 204 No
 * Content).
 *
 * `apiFetch` and `useAdminApi` are both built on this; prefer it directly when
 * you need the status or error message rather than just the data.
 */
export async function apiRequest<T>(
  path: string,
  options?: RequestInit,
  fallbackError = 'Request failed. Please try again.',
): Promise<ApiResult<T>> {
  const limit = options?.method === undefined ? READ_LIMIT_MS : CHANGE_LIMIT_MS
  let res: Response
  try {
    res = await fetch('/api' + path, {
      ...options,
      signal: options?.signal ?? AbortSignal.timeout(limit),
    })
  } catch {
    return { ok: false, status: 0, data: null, error: NETWORK_ERROR_MESSAGE, networkError: true }
  }

  // Several DELETE/PATCH endpoints answer 204 No Content with no body, so
  // skip parsing entirely when there is provably nothing to read — calling
  // `res.json()` on an empty body throws.
  const body = hasNoBody(res) ? null : await readJson(res)

  if (res.ok) {
    if (body === undefined) {
      return { ok: false, status: 0, data: null, error: UNREADABLE_MESSAGE, networkError: true }
    }
    return {
      ok: true,
      status: res.status,
      data: body as T,
      headers: res.headers,
    }
  }

  return {
    ok: false,
    status: res.status,
    data: body ?? null,
    error: messageFromBody(body, fallbackError),
    networkError: false,
  }
}

/**
 * Options for a request with a JSON body:
 * `apiRequest(path, sendJson('PATCH', { name }))`.
 */
export function sendJson(method: 'POST' | 'PUT' | 'PATCH' | 'DELETE', body: unknown): RequestInit {
  return { method, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }
}

/** Options for a POST with a form-encoded body (reading generate and draw send these). */
export function sendForm(body: URLSearchParams): RequestInit {
  return {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: body.toString(),
  }
}

/**
 * Generic fetch helper for public API calls. Returns the parsed body on success
 * or `null` on any failure. Use {@link apiRequest} when you need to tell failures
 * apart or surface the server's message.
 */
export async function apiFetch<T>(path: string, options?: RequestInit): Promise<T | null> {
  const result = await apiRequest<T>(path, options)
  return result.ok ? result.data : null
}
