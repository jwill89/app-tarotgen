import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { createApp, h, type App } from 'vue'
import { flushPromises } from '@vue/test-utils'
import { createRouter, createWebHistory, RouterView, type Router } from 'vue-router'
import { reportError, start } from '@/startup'
import { useToasts } from '@/composables/useToasts'
import { useUser } from '@/composables/useUser'
import { STORAGE_KEYS } from '@/constants'
import { problem, signIn, stubApi, testUser } from './helpers/app'
import { soon } from '../../../shared/test/web/wait.js'

const page = (text: string) => ({ render: () => h('p', text) })
const signedIn = { 'GET /auth/me': { body: { user: testUser() } } }
const signedOut = { 'GET /auth/me': { status: 401, body: problem('Not authenticated') } }
const down = { 'GET /auth/me': { status: 503, body: problem('Down.') } }
const pageText = () => document.body.textContent
const toastMessages = () => useToasts().toasts.value.map((t) => t.message)

let app: App | undefined
let router: Router | undefined

/** Boot an app with a page for everyone, one for readers and one whose code is missing. */
async function boot(path: string): Promise<void> {
  window.history.replaceState(null, '', path)
  router = createRouter({
    history: createWebHistory(),
    routes: [
      { path: '/privacy', component: page('Privacy') },
      { path: '/login', component: page('Log in') },
      { path: '/account', component: page('Your account'), meta: { userOnly: true } },
      {
        path: '/gone',
        component: () => Promise.reject(new TypeError('Failed to fetch the module')),
      },
    ],
  })
  router.beforeEach((to) => (to.meta.userOnly && !useUser().isLoggedIn.value ? '/login' : true))
  app = createApp({ render: () => h(RouterView) })
  await start(app, router)
  await flushPromises()
}

describe('start', () => {
  beforeEach(() => {
    sessionStorage.clear()
    signIn(null)
    useToasts().toasts.value = []
    document.body.innerHTML = '<div id="app"></div><div id="app-loading">Loading</div>'
    vi.spyOn(console, 'error').mockImplementation(() => {})
    vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(() => {
    app?.unmount()
    router?.options.history.destroy()
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it("opens a reader's own page in a new tab, where nobody is remembered yet", async () => {
    stubApi(signedIn)

    await boot('/account')

    expect(pageText()).toContain('Your account')
    expect(window.location.pathname).toBe('/account')
  })

  it('sends a visitor who turns out to be signed out to log in', async () => {
    stubApi(signedOut)

    await boot('/account')

    expect(pageText()).toContain('Log in')
  })

  it("doesn't hold a page that is for everyone for the session check", async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(() => new Promise<Response>(() => {})),
    )

    await boot('/privacy')

    expect(pageText()).toContain('Privacy')
  })

  it("asks once more when the first check fails, then says it couldn't tell", async () => {
    const api = stubApi(down)

    await boot('/account')

    expect(api).toHaveBeenCalledTimes(2)
    expect(pageText()).toContain('Log in')
    expect(toastMessages()).toEqual([
      "Couldn't check whether you're signed in. Reload the page to try again.",
    ])
  })

  it('keeps a remembered reader on their page through an outage', async () => {
    signIn(testUser())
    stubApi(down)

    await boot('/account')

    expect(pageText()).toContain('Your account')
    expect(toastMessages()).toEqual([])
  })

  it('takes the loading screen down once the page is up', async () => {
    stubApi(signedOut)

    await boot('/privacy')

    await soon(() => expect(document.getElementById('app-loading')).toBeNull())
  })

  it("says so when the first page's code can't be loaded, instead of loading for good", async () => {
    // Already reloaded for this page, so a second try goes to the reader.
    sessionStorage.setItem(
      STORAGE_KEYS.pageReload,
      JSON.stringify({ path: '/gone', at: Date.now() }),
    )
    stubApi(signedOut)

    await boot('/gone')

    expect(pageText()).toContain("TarotGen.io Couldn't Load")
    expect(pageText()).toContain('Try again')
    await soon(() => expect(document.getElementById('app-loading')).toBeNull())
  })
})

describe('reportError', () => {
  it('logs every error but says it once', () => {
    useToasts().toasts.value = []
    const logged = vi.spyOn(console, 'error').mockImplementation(() => {})

    reportError(new Error('one'), null, 'render')
    reportError(new Error('two'), null, 'render')

    expect(toastMessages()).toEqual([
      "Something went wrong on this page. Reload it if it isn't working.",
    ])
    expect(logged).toHaveBeenCalledTimes(2)
  })
})
