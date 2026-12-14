import { describe, it, expect, vi } from 'vitest'
import { useContact } from '@/composables/useContact'
import { NETWORK_ERROR_MESSAGE } from '@/composables/apiClient'
import { problemBody } from './helpers/api'

// Runs the composable's own submit logic, not a copy of it, so the spec fails
// when the real code changes.

function fakeResponse(body: unknown, { ok = true, status = 200 } = {}): Response {
  return { ok, status, json: async () => body } as unknown as Response
}

const message = { name: '  Alice ', email: 'alice@example.test ', message: ' Hello there ' }

describe('useContact.sendMessage', () => {
  it('POSTs the trimmed fields as JSON to /api/contacts', async () => {
    const fetchMock = vi.fn().mockResolvedValue(fakeResponse({ success: true }, { status: 201 }))
    vi.stubGlobal('fetch', fetchMock)

    const result = await useContact().sendMessage(message)

    expect(result.ok).toBe(true)
    expect(fetchMock).toHaveBeenCalledWith(
      '/api/contacts',
      expect.objectContaining({
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          name: 'Alice',
          email: 'alice@example.test',
          message: 'Hello there',
          turnstile_token: '',
        }),
      }),
    )
  })

  it('sends the solved Turnstile challenge along', async () => {
    const fetchMock = vi.fn().mockResolvedValue(fakeResponse({ success: true }, { status: 201 }))
    vi.stubGlobal('fetch', fetchMock)

    await useContact().sendMessage(message, 'cf-token')

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/contacts',
      expect.objectContaining({ body: expect.stringContaining('"turnstile_token":"cf-token"') }),
    )
  })

  it("passes the server's validation message through, with the field it is about", async () => {
    const errors = [{ message: 'Please enter a valid email.', location: 'body.email' }]
    const body = problemBody(422, 'Please enter a valid email.', { errors })
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(fakeResponse(body, { ok: false, status: 422 })),
    )

    expect(await useContact().sendMessage(message)).toMatchObject({
      ok: false,
      error: 'Please enter a valid email.',
      data: { errors },
    })
  })

  it('explains a rate limit (429) in its own words', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValue(fakeResponse(problemBody(429, 'Too many'), { ok: false, status: 429 })),
    )

    const result = await useContact().sendMessage(message)

    expect(result.ok).toBe(false)
    expect(!result.ok && result.error).toMatch(/too many messages recently/)
  })

  it('falls back to a generic message when the error has no body', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue(fakeResponse(null, { ok: false, status: 500 })),
    )

    expect(await useContact().sendMessage(message)).toMatchObject({
      ok: false,
      error: 'Failed to send your message. Please try again.',
    })
  })

  it('reports a network failure without throwing', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('offline')))

    expect(await useContact().sendMessage(message)).toMatchObject({
      ok: false,
      error: NETWORK_ERROR_MESSAGE,
    })
  })
})
