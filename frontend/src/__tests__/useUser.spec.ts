import { describe, it, expect, beforeEach, vi } from 'vitest'
import { nextTick } from 'vue'
import { onAccountChange, useUser } from '@/composables/useUser'
import { NETWORK_ERROR_MESSAGE } from '@/composables/apiClient'
import { STORAGE_KEYS } from '@/constants'
import { stubApi, signIn, testUser, problem } from './helpers/app'

const sentBody = (api: ReturnType<typeof stubApi>, call = 0): unknown =>
  JSON.parse(String(api.mock.calls[call]?.[1]?.body))

const offline = () => vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('offline')))

describe('useUser session', () => {
  beforeEach(() => {
    signIn(null)
    sessionStorage.clear()
  })

  it('takes the user the server reports', async () => {
    stubApi({ 'GET /auth/me': { body: { user: testUser({ display_name: 'Morgan' }) } } })
    const { fetchMe, currentUser, isLoggedIn } = useUser()

    await fetchMe()

    expect(currentUser.value?.display_name).toBe('Morgan')
    expect(isLoggedIn.value).toBe(true)
  })

  it('signs out locally when the session has expired', async () => {
    signIn(testUser())
    stubApi({ 'GET /auth/me': { status: 401, body: problem('Not authenticated') } })
    const { fetchMe, currentUser, isLoggedIn } = useUser()

    await fetchMe()

    expect(currentUser.value).toBeNull()
    expect(isLoggedIn.value).toBe(false)
  })

  it('treats an answer without a user as signed out', async () => {
    signIn(testUser())
    stubApi({ 'GET /auth/me': { body: { user: null } } })

    await useUser().fetchMe()

    expect(useUser().currentUser.value).toBeNull()
  })

  it.each([
    ['an outage', () => stubApi({ 'GET /auth/me': { status: 503, body: problem('Down.') } })],
    ['no connection', offline],
  ])(
    'keeps the user signed in through %s, which says nothing about the session',
    async (_c, fail) => {
      signIn(testUser())
      fail()

      expect(await useUser().fetchMe()).toBe(false)

      expect(useUser().isLoggedIn.value).toBe(true)
    },
  )

  it('gives up on a session check that never answers, so no page waits on it for good', async () => {
    const timeout = vi.spyOn(AbortSignal, 'timeout')
    const api = stubApi({ 'GET /auth/me': { body: { user: null } } })

    await useUser().fetchMe()

    expect(timeout).toHaveBeenCalled()
    expect(api.mock.calls[0]?.[1]?.signal).toBe(timeout.mock.results[0]?.value)
  })

  it("doesn't let a slow check undo the sign-in that overtook it", async () => {
    let answer: (r: Response) => void = () => {}
    vi.stubGlobal(
      'fetch',
      vi.fn(() => new Promise<Response>((resolve) => (answer = resolve))),
    )
    const checking = useUser().fetchMe()
    stubApi({ 'POST /auth/login': { body: { user: testUser() } } })
    await useUser().login('reader@example.test', 'correct horse')

    answer(new Response(null, { status: 401 }))
    await checking

    expect(useUser().isLoggedIn.value).toBe(true)
  })

  it('tells whoever asked when the account changes, not when its details do', () => {
    const forget = vi.fn()
    onAccountChange(forget)

    signIn(testUser({ user_id: 7 }))
    expect(forget).toHaveBeenCalledTimes(1)
    signIn(testUser({ user_id: 7, display_name: 'Renamed' }))
    expect(forget).toHaveBeenCalledTimes(1)
    signIn(testUser({ user_id: 8 }))
    signIn(null)
    expect(forget).toHaveBeenCalledTimes(3)
  })

  it('remembers the user for this tab, and forgets them on sign-out', async () => {
    signIn(testUser({ display_name: 'Morgan' }))
    await nextTick()
    expect(JSON.parse(sessionStorage.getItem(STORAGE_KEYS.currentUser) ?? 'null')).toMatchObject({
      display_name: 'Morgan',
    })

    signIn(null)
    await nextTick()
    expect(sessionStorage.getItem(STORAGE_KEYS.currentUser)).toBeNull()
  })

  it('starts from the remembered user, so a reload shows them signed in at once', async () => {
    sessionStorage.setItem(
      STORAGE_KEYS.currentUser,
      JSON.stringify(testUser({ display_name: 'Morgan' })),
    )
    vi.resetModules()

    const fresh = await import('@/composables/useUser')

    expect(fresh.useUser().currentUser.value?.display_name).toBe('Morgan')
  })
})

describe('useUser.login', () => {
  beforeEach(() => signIn(null))

  it('sends the credentials, remember-me and Turnstile token, then signs in', async () => {
    const user = testUser()
    const api = stubApi({ 'POST /auth/login': { body: { user } } })
    const { login, currentUser } = useUser()

    expect(await login('reader@example.test', 'correct horse', true, 'cf-token')).toEqual({
      ok: true,
    })

    expect(sentBody(api)).toEqual({
      email: 'reader@example.test',
      password: 'correct horse',
      remember_me: true,
      turnstile_token: 'cf-token',
    })
    expect(currentUser.value).toEqual(user)
  })

  it("stays signed out and passes the server's reason on", async () => {
    stubApi({ 'POST /auth/login': { status: 401, body: problem('Invalid email or password.') } })
    const { login, currentUser } = useUser()

    expect(await login('reader@example.test', 'wrong')).toEqual({
      ok: false,
      error: 'Invalid email or password.',
    })
    expect(currentUser.value).toBeNull()
  })

  it('reports a network failure', async () => {
    offline()

    expect(await useUser().login('a@b.test', 'pw')).toEqual({
      ok: false,
      error: NETWORK_ERROR_MESSAGE,
    })
  })
})

describe('useUser.logout', () => {
  it('signs out', async () => {
    signIn(testUser())
    stubApi({ 'POST /auth/logout': { status: 204 } })

    expect(await useUser().logout()).toEqual({ ok: true })

    expect(useUser().currentUser.value).toBeNull()
  })

  it('signs out when the session had already ended', async () => {
    signIn(testUser())
    stubApi({ 'POST /auth/logout': { status: 401, body: problem('Not authenticated') } })

    expect(await useUser().logout()).toEqual({ ok: true })

    expect(useUser().isLoggedIn.value).toBe(false)
  })

  it('stays signed in, and says so, while the server still has the session', async () => {
    signIn(testUser())
    offline()

    expect(await useUser().logout()).toEqual({ ok: false, error: NETWORK_ERROR_MESSAGE })

    expect(useUser().isLoggedIn.value).toBe(true)
  })
})

describe('useUser.register', () => {
  it('creates the account with the display name the API expects', async () => {
    const api = stubApi({
      'POST /auth/register': {
        status: 201,
        body: { message: 'Check your email to activate your account.' },
      },
    })

    const res = await useUser().register('new@example.test', 'Newcomer')

    expect(sentBody(api)).toEqual({
      email: 'new@example.test',
      display_name: 'Newcomer',
    })
    expect(res).toEqual({
      ok: true,
      message: 'Check your email to activate your account.',
      activationLink: undefined,
    })
  })

  it('passes on the activation link a server without email hands back', async () => {
    stubApi({
      'POST /auth/register': {
        status: 201,
        body: { message: 'Created.', activation_link: 'http://localhost/activate?token=t' },
      },
    })

    const res = await useUser().register('new@example.test', 'Newcomer')

    expect(res.activationLink).toBe('http://localhost/activate?token=t')
  })

  it('returns every field the server refused', async () => {
    stubApi({
      'POST /auth/register': {
        status: 422,
        body: problem(
          'Please enter a valid email address. Display name must be between 3 and 30 characters.',
          {
            errors: [
              { message: 'Please enter a valid email address.', location: 'body.email' },
              {
                message: 'Display name must be between 3 and 30 characters.',
                location: 'body.display_name',
              },
            ],
          },
        ),
      },
    })

    expect(await useUser().register('not-an-email', 'X')).toEqual({
      ok: false,
      errors: [
        'Please enter a valid email address.',
        'Display name must be between 3 and 30 characters.',
      ],
    })
  })

  it('returns a taken display name as its one error', async () => {
    stubApi({
      'POST /auth/register': { status: 409, body: problem('That display name is already taken.') },
    })

    expect(await useUser().register('new@example.test', 'Reader')).toEqual({
      ok: false,
      errors: ['That display name is already taken.'],
    })
  })

  it('falls back to the single error when there is no list', async () => {
    stubApi({ 'POST /auth/register': { status: 429, body: problem('Too many attempts.') } })

    expect(await useUser().register('a@b.test', 'X')).toEqual({
      ok: false,
      errors: ['Too many attempts.'],
    })
  })

  it('explains a failure with no body in its own words', async () => {
    stubApi({ 'POST /auth/register': { status: 500 } })

    expect(await useUser().register('a@b.test', 'X')).toEqual({
      ok: false,
      errors: ['Registration failed.'],
    })
  })
})

describe('useUser account recovery', () => {
  it('activates an account from its emailed token', async () => {
    const api = stubApi({
      'POST /auth/activate': { body: { message: 'Your account is now active.' } },
    })

    expect(await useUser().activate('tok', 'a long passphrase')).toEqual({
      ok: true,
      message: 'Your account is now active.',
    })
    expect(sentBody(api)).toEqual({ token: 'tok', password: 'a long passphrase' })
  })

  it('says why an activation link was refused', async () => {
    stubApi({
      'POST /auth/activate': {
        status: 422,
        body: problem('Link expired.', {
          errors: [{ message: 'Link expired.', location: 'body.token' }],
        }),
      },
    })

    expect(await useUser().activate('old', 'a long passphrase')).toEqual({
      ok: false,
      error: 'Link expired.',
      refused: true,
    })
  })

  it("doesn't take a refused password for a refused link", async () => {
    stubApi({
      'POST /auth/activate': {
        status: 422,
        body: problem('Too short.', {
          errors: [{ message: 'Too short.', location: 'body.password' }],
        }),
      },
    })

    expect(await useUser().activate('tok', 'short')).toEqual({
      ok: false,
      error: 'Too short.',
      refused: false,
    })
  })

  it("doesn't take an outage for a refused activation link", async () => {
    offline()

    expect(await useUser().activate('tok', 'a long passphrase')).toMatchObject({
      ok: false,
      refused: false,
    })
  })

  it('asks for a reset email and passes on a dev reset link', async () => {
    const api = stubApi({
      'POST /auth/forgot-password': {
        body: { message: 'If that account exists…', reset_link: 'http://localhost/r?t=1' },
      },
    })

    expect(await useUser().requestPasswordReset('reader@example.test')).toEqual({
      ok: true,
      message: 'If that account exists…',
      resetLink: 'http://localhost/r?t=1',
    })
    expect(sentBody(api)).toEqual({ email: 'reader@example.test' })
  })

  it('reports why a reset email could not be requested', async () => {
    stubApi({ 'POST /auth/forgot-password': { status: 429, body: problem('Slow down.') } })

    expect(await useUser().requestPasswordReset('reader@example.test')).toEqual({
      ok: false,
      message: 'Slow down.',
    })
  })

  it("checks who is signed in after a reset, which ended that account's sessions", async () => {
    signIn(testUser())
    stubApi({
      'POST /auth/reset-password': { body: { message: 'Password updated.' } },
      'GET /auth/me': { status: 401, body: problem('Not authenticated') },
    })

    await useUser().resetPassword('tok', 'a new passphrase')

    expect(useUser().isLoggedIn.value).toBe(false)
  })

  it('sets the new password with the token from the link', async () => {
    signIn(null)
    const api = stubApi({ 'POST /auth/reset-password': { body: { message: 'Password updated.' } } })

    expect(await useUser().resetPassword('tok', 'a new passphrase')).toEqual({
      ok: true,
      message: 'Password updated.',
    })
    expect(sentBody(api)).toEqual({
      token: 'tok',
      password: 'a new passphrase',
      remove_other_sign_ins: false,
    })
  })

  it('says why a new password was refused', async () => {
    stubApi({ 'POST /auth/reset-password': { status: 422 } })

    expect(await useUser().resetPassword('tok', 'pw')).toEqual({
      ok: false,
      error: 'Reset failed.',
    })
  })
})
