import { describe, it, expect, beforeEach, vi } from 'vitest'

// useAdminApi() calls useRouter() from vue-router, which only works inside a
// component setup. Mock it so the composable can run standalone.
const { pushMock } = vi.hoisted(() => ({ pushMock: vi.fn() }))
vi.mock('vue-router', () => ({
  useRouter: () => ({
    push: pushMock,
    currentRoute: { value: { fullPath: '/admin/decks?page=2' } },
  }),
}))

import {
  apiFetch,
  apiRequest,
  explainSessionEnd,
  fieldErrors,
  NETWORK_ERROR_MESSAGE,
  useAdminApi,
  readApiError,
} from '@/composables/useApi'
import { useUser } from '@/composables/useUser'
import { useToasts } from '@/composables/useToasts'
import { problemBody } from './helpers/api'

/** Build a minimal Response-like object for the fetch mock. */
function fakeResponse(body: unknown, { ok = true, status = 200 } = {}): Response {
  return { ok, status, json: async () => body } as unknown as Response
}

describe('apiFetch', () => {
  beforeEach(() => {
    pushMock.mockClear()
  })

  it('prefixes /api and returns parsed JSON on success', async () => {
    const fetchMock = vi.fn().mockResolvedValue(fakeResponse([{ id: 1 }]))
    vi.stubGlobal('fetch', fetchMock)

    const result = await apiFetch<{ id: number }[]>('/decks')

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/decks')
    expect(result).toEqual([{ id: 1 }])
  })

  it('returns null on a non-ok response', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(fakeResponse(null, { ok: false, status: 500 })),
    )
    expect(await apiFetch('/decks')).toBeNull()
  })

  it('returns null when fetch rejects (network error)', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')))
    expect(await apiFetch('/decks')).toBeNull()
  })
})

describe('apiRequest', () => {
  it('returns ok with parsed data and status on success', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(fakeResponse({ id: 1 }, { status: 201 })))

    const res = await apiRequest<{ id: number }>('/decks')

    expect(res).toEqual({ ok: true, status: 201, data: { id: 1 } })
  })

  it('on an error status returns the server message, status, body, and networkError=false', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValue(fakeResponse(problemBody(422, 'Bad deck'), { ok: false, status: 422 })),
    )

    const res = await apiRequest('/decks')

    expect(res.ok).toBe(false)
    if (!res.ok) {
      expect(res.status).toBe(422)
      expect(res.error).toBe('Bad deck')
      expect(res.networkError).toBe(false)
      expect(res.data).toEqual(problemBody(422, 'Bad deck'))
    }
  })

  it('gives up on a request that is never answered, so no page waits on it for good', async () => {
    const limit = new AbortController()
    const timeout = vi.spyOn(AbortSignal, 'timeout').mockReturnValue(limit.signal)
    vi.stubGlobal('fetch', (_path: string, { signal }: { signal: AbortSignal }) => {
      return new Promise((_resolve, reject) => {
        signal.addEventListener('abort', () => {
          reject(new DOMException('The request timed out.', 'TimeoutError'))
        })
      })
    })

    const read = apiRequest('/decks')
    const change = apiRequest('/decks', { method: 'POST' })
    limit.abort()

    const gaveUp = { ok: false, status: 0, networkError: true, error: NETWORK_ERROR_MESSAGE }
    expect(await read).toMatchObject(gaveUp)
    expect(await change).toMatchObject(gaveUp)
    const [readLimit, changeLimit] = timeout.mock.calls.map(([ms]) => ms)
    expect(changeLimit).toBeGreaterThan(readLimit ?? Infinity)
  })

  it('counts an answer that was cut off as a failure, though it began well', async () => {
    const cutOff = new Response('{"cards":[{"name":"The F', { status: 200 })
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(cutOff))

    expect(await apiRequest('/readings/abc')).toEqual({
      ok: false,
      status: 0,
      data: null,
      networkError: true,
      error: "The server's answer couldn't be read. Please try again.",
    })
  })

  it('uses the supplied fallback when the error body has no message', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(fakeResponse({}, { ok: false, status: 500 })))

    const res = await apiRequest('/decks', undefined, 'Custom fallback.')

    expect(res.ok).toBe(false)
    if (!res.ok) {
      expect(res.error).toBe('Custom fallback.')
    }
  })

  it('flags transport failures with networkError=true and status 0', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')))

    const res = await apiRequest('/decks')

    expect(res.ok).toBe(false)
    if (!res.ok) {
      expect(res.networkError).toBe(true)
      expect(res.status).toBe(0)
    }
  })

  it('returns ok with null data for a 204 No Content (no body parse)', async () => {
    // A 204 double whose json() would throw if called — asserts the client
    // does not attempt to parse an empty body.
    const jsonSpy = vi.fn(async () => {
      throw new Error('should not be called')
    })
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        ok: true,
        status: 204,
        json: jsonSpy,
        headers: new Headers(),
      }),
    )

    const res = await apiRequest('/account/readings/abc')

    expect(res).toEqual({ ok: true, status: 204, data: null, headers: expect.any(Headers) })
    expect(jsonSpy).not.toHaveBeenCalled()
  })

  it('returns ok with null data when Content-Length is 0', async () => {
    const jsonSpy = vi.fn(async () => {
      throw new Error('should not be called')
    })
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        ok: true,
        status: 200,
        json: jsonSpy,
        headers: new Headers({ 'content-length': '0' }),
      }),
    )

    const res = await apiRequest('/account/favorites/public/1')

    expect(res).toEqual({ ok: true, status: 200, data: null, headers: expect.any(Headers) })
    expect(jsonSpy).not.toHaveBeenCalled()
  })

  it('passes response headers through on success (e.g. X-Total-Count)', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        ok: true,
        status: 200,
        json: async () => [],
        headers: new Headers({ 'x-total-count': '42' }),
      }),
    )

    const res = await apiRequest<unknown[]>('/account/readings?limit=25&offset=0')

    expect(res.ok && res.headers?.get('X-Total-Count')).toBe('42')
  })
})

describe('readApiError', () => {
  it("extracts the problem's detail", async () => {
    const res = new Response(JSON.stringify(problemBody(422, 'Bad deck')), { status: 422 })
    expect(await readApiError(res, 'fallback')).toBe('Bad deck')
  })

  it('falls back when there is no detail', async () => {
    const res = new Response(JSON.stringify({ ok: true }), { status: 500 })
    expect(await readApiError(res, 'fallback')).toBe('fallback')
  })

  it('falls back for a body that is not problem details', async () => {
    const res = new Response(JSON.stringify({ error: 'Bad deck' }), { status: 422 })
    expect(await readApiError(res, 'fallback')).toBe('fallback')
  })

  it('falls back for a non-JSON body', async () => {
    const res = new Response('<html>oops</html>', { status: 500 })
    expect(await readApiError(res, 'fallback')).toBe('fallback')
  })

  it('falls back for a blank detail', async () => {
    const res = new Response(JSON.stringify(problemBody(422, '   ')), { status: 422 })
    expect(await readApiError(res, 'fallback')).toBe('fallback')
  })
})

describe('fieldErrors', () => {
  it("lists a failed validation's fields", () => {
    const errors = [
      { message: 'Please enter a valid email address.', location: 'body.email' },
      { message: 'Name is required.', location: 'body.name' },
    ]

    expect(fieldErrors(problemBody(422, 'Two fields need fixing.', { errors }))).toEqual(errors)
  })

  it('is empty for a problem without fields, or a body that is no problem', () => {
    expect(fieldErrors(problemBody(409, 'That display name is already taken.'))).toEqual([])
    expect(fieldErrors({ errors: [{ message: 'x', location: 'body' }] })).toEqual([])
    expect(fieldErrors(null)).toEqual([])
  })

  it('skips an entry that is not a field error', () => {
    const body = problemBody(422, 'No.', {
      errors: [
        { message: 'Kept.', location: 'body.name' },
        { message: 'No location.' },
        'text',
      ] as never,
    })

    expect(fieldErrors(body)).toEqual([{ message: 'Kept.', location: 'body.name' }])
  })
})

describe('useAdminApi', () => {
  beforeEach(() => {
    pushMock.mockClear()
    useUser().currentUser.value = { user_id: 1, is_admin: true } as never
    useToasts().toasts.value = []
    // Failure toasts are mirrored to the console; keep the run quiet.
    vi.spyOn(console, 'error').mockImplementation(() => {})
    vi.spyOn(console, 'warn').mockImplementation(() => {})
  })

  it('prefixes /api/admin and returns JSON on success', async () => {
    const fetchMock = vi.fn().mockResolvedValue(fakeResponse({ ok: true }))
    vi.stubGlobal('fetch', fetchMock)

    const result = await useAdminApi().get<{ ok: boolean }>('/decks')

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/admin/decks',
      expect.objectContaining({
        headers: { 'Content-Type': 'application/json' },
      }),
    )
    expect(result).toEqual({ ok: true })
  })

  describe('when the session has expired', () => {
    const messages = () => useToasts().toasts.value.map((t) => t.message)

    beforeEach(() => {
      vi.stubGlobal(
        'fetch',
        vi.fn(async () =>
          fakeResponse(problemBody(401, 'Not authenticated'), { ok: false, status: 401 }),
        ),
      )
    })

    it('a read signs the user out and goes to login, to return here after', async () => {
      const result = await useAdminApi().get('/decks')

      expect(result).toBeNull()
      expect(useUser().currentUser.value).toBeNull()
      expect(pushMock).toHaveBeenCalledWith({
        name: 'login',
        query: { redirect: '/admin/decks?page=2' },
      })
      expect(messages()).toEqual(['Your session has ended. Please sign in again.'])
    })

    it('says so once when a page loads several things', async () => {
      const api = useAdminApi()
      await Promise.all([api.get('/decks'), api.get('/decks/pending'), api.getResult('/users')])

      expect(messages()).toEqual(['Your session has ended. Please sign in again.'])
    })

    it('a change stays on the page, and says how to send it again', async () => {
      const api = useAdminApi()
      const tries = [
        () => api.post('/decks', {}),
        () => api.put('/decks/1', {}),
        () => api.patch('/decks/1', {}),
        () => api.del('/decks/1'),
      ]
      for (const attempt of tries) {
        useToasts().toasts.value = []
        expect(await attempt()).toBeNull()
        expect(messages()).toEqual([
          'Your session has ended. Sign in again in another tab, then try again.',
        ])
      }

      expect(useUser().currentUser.value).not.toBeNull()
      expect(pushMock).not.toHaveBeenCalled()
    })

    it('sendResult hands a form the same message to show itself', async () => {
      const result = await useAdminApi().sendResult('PUT', '/decks/1', {})

      expect(result).toMatchObject({
        ok: false,
        status: 401,
        error: 'Your session has ended. Sign in again in another tab, then try again.',
      })
      expect(messages()).toEqual([])
      expect(pushMock).not.toHaveBeenCalled()
    })
  })

  it('returns null on other error statuses without redirecting', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(fakeResponse(null, { ok: false, status: 404 })),
    )

    const result = await useAdminApi().get('/decks')

    expect(result).toBeNull()
    expect(pushMock).not.toHaveBeenCalled()
  })

  it('sends POST with a JSON-encoded body', async () => {
    const fetchMock = vi.fn().mockResolvedValue(fakeResponse({ created: true }))
    vi.stubGlobal('fetch', fetchMock)

    await useAdminApi().post('/decks', { name: 'New Deck' })

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/admin/decks',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({ name: 'New Deck' }),
      }),
    )
  })

  it('sends PATCH with a JSON-encoded body', async () => {
    const fetchMock = vi.fn().mockResolvedValue(fakeResponse({ updated: true }))
    vi.stubGlobal('fetch', fetchMock)

    await useAdminApi().patch('/decks/5', { usable: true })

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/admin/decks/5',
      expect.objectContaining({
        method: 'PATCH',
        body: JSON.stringify({ usable: true }),
      }),
    )
  })

  it('sends DELETE requests', async () => {
    const fetchMock = vi.fn().mockResolvedValue(fakeResponse({ success: true }))
    vi.stubGlobal('fetch', fetchMock)

    await useAdminApi().del('/decks/5')

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/admin/decks/5',
      expect.objectContaining({
        method: 'DELETE',
      }),
    )
  })

  it('del returns true on a 204 No Content success, so callers still refresh', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(fakeResponse(null, { status: 204 })))
    expect(await useAdminApi().del('/pending-spreads/7')).toBe(true)
  })

  it('del returns true when what it deletes is already gone, so the row kept for it can go too', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValue(
          fakeResponse(problemBody(404, 'Deck not found'), { ok: false, status: 404 }),
        ),
    )

    expect(await useAdminApi().del('/decks/5')).toBe(true)
    expect(useToasts().toasts.value.map((t) => t.message)).toEqual(['Deck not found'])
  })

  it('del returns the JSON body when the DELETE responds with one', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(fakeResponse({ deleted: 3 })))
    expect(await useAdminApi().del<{ deleted: number }>('/readings/clean')).toEqual({ deleted: 3 })
  })

  it('del returns null when the DELETE fails', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(fakeResponse(problemBody(500, 'nope'), { ok: false, status: 500 })),
    )
    expect(await useAdminApi().del('/decks/5')).toBeNull()
  })

  it('returns null when fetch rejects', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')))
    expect(await useAdminApi().get('/decks')).toBeNull()
  })

  it('toasts why a GET failed', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValue(
          fakeResponse(problemBody(404, 'Spread not found'), { ok: false, status: 404 }),
        ),
    )

    await useAdminApi().get('/spreads/99')

    expect(useToasts().toasts.value.map((t) => t.message)).toEqual(['Spread not found'])
  })

  it('getResult hands a page the whole failure to show itself, toasting nothing', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValue(
          fakeResponse(problemBody(404, 'Spread not found'), { ok: false, status: 404 }),
        ),
    )

    const result = await useAdminApi().getResult('/spreads/99')

    expect(result).toMatchObject({ ok: false, status: 404, error: 'Spread not found' })
    expect(useToasts().toasts.value).toEqual([])
    expect(pushMock).not.toHaveBeenCalled()
  })

  it('getResult returns the data on success', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(fakeResponse({ spread_id: 1 })))

    expect(await useAdminApi().getResult('/spreads/1')).toMatchObject({
      ok: true,
      data: { spread_id: 1 },
    })
  })

  it('getResult still drops to the login page on a 401', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(fakeResponse(null, { ok: false, status: 401 })),
    )

    const result = await useAdminApi().getResult('/spreads/1')

    expect(result.ok).toBe(false)
    expect(useUser().currentUser.value).toBeNull()
    expect(pushMock).toHaveBeenCalledWith({
      name: 'login',
      query: { redirect: '/admin/decks?page=2' },
    })
  })

  it('sendResult hands a form the whole refusal, toasting only a success', async () => {
    const errors = [{ message: 'Name is required.', location: 'body.name' }]
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(
        fakeResponse(problemBody(422, 'Name is required.', { errors }), { ok: false, status: 422 }),
      )
      .mockResolvedValueOnce(fakeResponse({ deck_id: 1 }))
    vi.stubGlobal('fetch', fetchMock)
    const api = useAdminApi()

    const refused = await api.sendResult('POST', '/decks', { name: '' }, 'Deck created.')
    expect(refused).toMatchObject({ ok: false, status: 422, error: 'Name is required.' })
    expect(fieldErrors(refused.data)).toEqual(errors)
    expect(useToasts().toasts.value).toEqual([])

    await api.sendResult('POST', '/decks', { name: 'Thoth' }, 'Deck created.')
    expect(useToasts().toasts.value.map((t) => t.message)).toEqual(['Deck created.'])
    expect(fetchMock).toHaveBeenLastCalledWith(
      '/api/admin/decks',
      expect.objectContaining({ method: 'POST', body: JSON.stringify({ name: 'Thoth' }) }),
    )
  })
})

describe('explainSessionEnd', () => {
  it('rewords only a 401', () => {
    const refused = { ok: false, status: 409, data: null, error: 'Taken.', networkError: false }
    const expired = { ...refused, status: 401, error: 'Not authenticated' }

    expect(explainSessionEnd(refused as never)).toBe(refused)
    expect(explainSessionEnd(expired as never)).toMatchObject({
      status: 401,
      error: 'Your session has ended. Sign in again in another tab, then try again.',
    })
  })
})
