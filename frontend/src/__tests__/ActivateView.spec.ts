import { describe, it, expect, afterEach, vi } from 'vitest'
import ActivateView from '@/views/ActivateView.vue'
import { mountWithApp, cleanup, stubApi, problem } from './helpers/app'
import { button, click, labeled, typeInto } from './helpers/page'

const text = (el: Element) => el.textContent.replace(/\s+/g, ' ').trim()
const pageText = () => text(document.body)
const links = () =>
  [...document.body.querySelectorAll('a')].map((a) => [text(a), a.getAttribute('href')])

const refusedLink = problem('This activation link has expired.', {
  errors: [{ message: 'This activation link has expired.', location: 'body.token' }],
})

async function choose(password: string, confirm = password) {
  await typeInto(labeled('Password'), password)
  await typeInto(labeled('Confirm Password'), confirm)
  await click(button('Activate Account'))
}

describe('ActivateView', () => {
  afterEach(cleanup)

  it('activates the account with the password chosen, then points to login', async () => {
    const api = stubApi({
      'POST /auth/activate': { body: { message: 'Your account is now active.' } },
    })
    await mountWithApp(ActivateView, { path: '/activate?token=tok123' })
    // Opening the link does nothing yet: a mail scanner that does can't use it up.
    expect(api).not.toHaveBeenCalled()

    await choose('a long passphrase')

    expect(JSON.parse(String(api.mock.calls[0]?.[1]?.body))).toEqual({
      token: 'tok123',
      password: 'a long passphrase',
    })
    expect(pageText()).toContain('Your account is now active.')
    expect(links()).toContainEqual(['Log In', '/login'])
  })

  it('catches mismatched passwords before sending', async () => {
    const api = stubApi({})
    await mountWithApp(ActivateView, { path: '/activate?token=tok123' })

    await choose('a long passphrase', 'a long passphrasf')

    expect(api).not.toHaveBeenCalled()
    expect(document.body.querySelector('.notification')?.textContent).toContain(
      'Passwords do not match.',
    )
  })

  it('keeps the form when the password is refused', async () => {
    stubApi({
      'POST /auth/activate': {
        status: 422,
        body: problem('Too short.', {
          errors: [{ message: 'Too short.', location: 'body.password' }],
        }),
      },
    })
    await mountWithApp(ActivateView, { path: '/activate?token=tok123' })

    await choose('short')

    expect(pageText()).toContain('Too short.')
    expect(button('Activate Account')).toBeTruthy()
    expect(links()).not.toContainEqual(['Register again', '/register'])
  })

  it('can be sent again when the server could not be reached', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('offline')))
    await mountWithApp(ActivateView, { path: '/activate?token=tok123' })

    await choose('a long passphrase')
    expect(document.body.querySelector('.notification')).not.toBeNull()
    stubApi({ 'POST /auth/activate': { body: {} } })
    await click(button('Activate Account'))

    // No message from the server: the page still confirms in its own words.
    expect(pageText()).toContain('Your account is now active.')
  })

  it('explains a refused link and offers to log in or register again', async () => {
    stubApi({ 'POST /auth/activate': { status: 422, body: refusedLink } })
    await mountWithApp(ActivateView, { path: '/activate?token=old' })

    await choose('a long passphrase')

    expect(pageText()).toContain('This activation link has expired.')
    expect(links()).toContainEqual(['Log In', '/login'])
    expect(links()).toContainEqual(['Register again', '/register'])
  })

  it("doesn't ask for a password for a link with no token", async () => {
    const api = stubApi({})
    await mountWithApp(ActivateView, { path: '/activate' })

    expect(api).not.toHaveBeenCalled()
    expect(pageText()).toContain('No activation token was provided.')
    expect(document.body.querySelector('form')).toBeNull()
  })
})
