import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { shallowReactive, type Component } from 'vue'
import AdminListPage from '@/components/admin/AdminListPage.vue'
import type { AdminList } from '@/composables/useAdminList'
import { routes } from '@/router/routes'
import {
  mountWithApp,
  cleanup,
  testWebRouter,
  testUser,
  signIn,
  stubApi,
  problem,
  lazyLoad,
} from './helpers/app'
import { alerts, button, click, mountPage, resetPageState, toasts } from './helpers/page'

const backToSpreads = { to: { name: 'admin-spreads' }, label: 'Back to Spreads' }

describe('AdminListPage', () => {
  afterEach(cleanup)

  it('titles the page and holds its content', async () => {
    const { wrapper } = await mountWithApp(AdminListPage, {
      props: { title: 'Manage Users', subtitle: 'Everyone with an account.' },
      slots: { default: '<table><caption>Users</caption></table>' },
    })

    expect(wrapper.get('h1').text()).toBe('Manage Users')
    expect(wrapper.text()).toContain('Everyone with an account.')
    expect(wrapper.find('caption').text()).toBe('Users')
  })

  it('leads back to the admin dashboard', async () => {
    const { wrapper, router } = await mountWithApp(AdminListPage, {
      props: { title: 'Manage Users' },
      path: '/admin/users',
    })

    const back = wrapper.get('a')
    expect(back.text()).toBe('Back to Dashboard')
    expect(back.attributes('href')).toBe(router.resolve({ name: 'admin-dashboard' }).href)

    await back.trigger('click')
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('admin-dashboard'), lazyLoad)
  })

  it('leads back where the page says instead', async () => {
    const { wrapper, router } = await mountWithApp(AdminListPage, {
      props: { title: 'Spread Categories', back: backToSpreads },
      path: '/admin/spreads/categories',
    })

    const back = wrapper.get('a')
    expect(back.text()).toBe('Back to Spreads')
    expect(back.attributes('href')).toBe('/admin/spreads')

    // A plain link: the list is pushed as a new page.
    await back.trigger('click')
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('admin-spreads'), lazyLoad)
  })

  it('puts actions beside the title only when there are some', async () => {
    const withActions = await mountWithApp(AdminListPage, {
      props: { title: 'Decks' },
      slots: { actions: '<button type="button">Add Deck</button>' },
    })
    expect(withActions.wrapper.get('.page-header__actions').text()).toBe('Add Deck')

    const without = await mountWithApp(AdminListPage, { props: { title: 'Decks' } })
    expect(without.wrapper.find('.page-header__actions').exists()).toBe(false)
  })

  describe('what its lists are doing', () => {
    const listOf = (name: string, state: Partial<AdminList> = {}) =>
      shallowReactive<AdminList>({
        name,
        rows: [],
        shown: undefined,
        loaded: false,
        loading: false,
        failure: null,
        load: vi.fn(() => Promise.resolve(true)),
        ...state,
      })

    const mountList = (list: AdminList, alongside: AdminList[] = []) =>
      mountWithApp(AdminListPage, {
        props: { title: 'Decks', list, alongside },
        slots: { default: '<p>No decks yet.</p>' },
      })

    it('holds the page back until its list has loaded', async () => {
      const decks = listOf('the decks', { loading: true })
      const { wrapper } = await mountList(decks)

      expect(wrapper.text()).toContain('Loading the decks…')
      expect(wrapper.text()).not.toContain('No decks yet.')

      Object.assign(decks, { loading: false, loaded: true })
      await flushPromises()

      expect(wrapper.text()).not.toContain('Loading')
      expect(wrapper.text()).toContain('No decks yet.')
    })

    it('says what failed, in place of the page, and tries only that again', async () => {
      const decks = listOf('the decks', { failure: 'The database is busy.' })
      const systems = listOf('the deck systems', { loaded: true })
      const { wrapper } = await mountList(decks, [systems])

      expect(wrapper.get('[role="alert"]').text()).toContain(
        "Couldn't load the decks. The database is busy.",
      )
      expect(wrapper.text()).not.toContain('No decks yet.')

      await wrapper.get('[role="alert"] button').trigger('click')
      expect(decks.load).toHaveBeenCalledTimes(1)
      expect(systems.load).not.toHaveBeenCalled()

      // Waiting for the second try, it stays put rather than flickering away.
      decks.loading = true
      await flushPromises()
      expect(wrapper.get('[role="alert"] button').attributes('disabled')).toBeDefined()
    })

    it('keeps the page when a reload fails, or a list it only uses', async () => {
      const { wrapper } = await mountList(listOf('the decks', { loaded: true, failure: 'Busy.' }), [
        listOf('the deck systems', { failure: 'Down.' }),
      ])

      expect(wrapper.get('[role="alert"]').text()).toContain(
        "Couldn't load the decks and the deck systems. Busy.",
      )
      expect(wrapper.text()).toContain('No decks yet.')
    })
  })

  // Each page's own list, refused and then not: what it says, and what it must not.
  describe('on every admin page', () => {
    beforeEach(() => {
      resetPageState()
      signIn(testUser({ is_admin: true }))
      vi.spyOn(console, 'error').mockImplementation(() => {})
      vi.spyOn(console, 'warn').mockImplementation(() => {})
    })

    const summary = {
      counts: { decks: 12 },
      stats: {
        totals: { readings: 1, last7: 1, last30: 1 },
        byType: { freeDraw: 1, spread: 0, custom: 0 },
        topDecks: [],
        topSpreads: [],
        daily: [],
      },
    }

    it.each([
      ['admin-decks', ['/decks', '/decks/pending', '/deck-systems'], 'No decks yet.', []],
      ['admin-deck-systems', ['/deck-systems', '/deck-systems/pending'], 'No deck systems', []],
      ['admin-deck-system-submissions', ['/deck-systems/pending'], 'No pending submissions', []],
      ['admin-special-cards', ['/decks'], 'No special cards', []],
      ['admin-spreads', ['/spreads', '/pending-spreads'], 'No spreads yet.', []],
      [
        'admin-spread-submissions',
        ['/pending-spreads', '/spread-categories'],
        'No pending submissions',
        [],
      ],
      ['admin-spread-categories', ['/spread-categories'], 'Add a category', []],
      ['admin-readings', ['/readings'], 'Showing 0 of 0 readings', { rows: [], total: 0 }],
      ['admin-users', ['/users'], 'No accounts yet.', []],
      ['admin-contacts', ['/contacts'], 'No contact submissions', []],
      ['admin-card-reports', ['/card-reports'], 'No reported cards', []],
      ['admin-dashboard', ['/summary'], 'Total readings', summary],
    ])(
      '%s tells a list that failed from an empty one, and tries again',
      async (name, reads, loadedText, body) => {
        let up = false
        stubApi(
          Object.fromEntries(
            reads.map((read) => [
              `GET /admin${read}`,
              () => (up ? { body } : { status: 503, body: problem('The database is busy.') }),
            ]),
          ),
        )
        const route = routes.find((r) => r.name === name)
        const load = route?.component as (() => Promise<{ default: Component }>) | undefined
        if (!route || !load) {
          throw new Error(`No route "${name}"`)
        }
        await mountPage((await load()).default, { path: route.path })

        expect(alerts()).toHaveLength(1)
        expect(alerts()[0]).toMatch(/^Couldn't load the .+\. The database is busy\./)
        expect(document.body.textContent).not.toContain(loadedText)
        expect(document.body.textContent).not.toContain('Loading')
        expect(toasts()).toEqual([])

        up = true
        await click(button('Try again'))

        expect(alerts()).toEqual([])
        expect(document.body.textContent).toContain(loadedText)
      },
      lazyLoad.timeout * 2,
    )
  })

  describe('a returning link (a page opened from the one it leads back to)', () => {
    const returning = { ...backToSpreads, returning: true }

    /** The editor, opened from the list or straight from `entry`. */
    async function openEditor(entry: string) {
      const router = testWebRouter()
      await router.push(entry)
      if (entry !== '/admin/spreads/new') {
        await router.push('/admin/spreads/new')
      }
      const { wrapper } = await mountWithApp(AdminListPage, {
        props: { title: 'Add Spread', back: returning },
        router,
        path: '/admin/spreads/new',
      })
      return { router, back: wrapper.get('a') }
    }

    it('steps back to the list when the list is the previous page', async () => {
      const { router, back } = await openEditor('/admin/spreads')
      const entries = window.history.length

      await back.trigger('click')
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('admin-spreads'), lazyLoad)

      expect(window.history.length).toBe(entries)
      expect(window.history.state.forward).toBe('/admin/spreads/new')
    })

    it('replaces the page with the list when the admin came from elsewhere', async () => {
      const { router, back } = await openEditor('/admin')
      const entries = window.history.length

      await back.trigger('click')
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('admin-spreads'), lazyLoad)

      expect(window.history.length).toBe(entries)
      expect(window.history.state.back).toBe('/admin')
    })

    it('leaves a click meant for a new tab to the browser', async () => {
      const { router, back } = await openEditor('/admin/spreads')

      expect(back.attributes('href')).toBe('/admin/spreads')
      await back.trigger('click', { ctrlKey: true })
      await flushPromises()

      expect(router.currentRoute.value.name).toBe('admin-spread-new')
    })
  })
})
