import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { RouterView } from 'vue-router'
import DecksView from '@/views/admin/DecksView.vue'
import { SESSION_ENDED } from '@/composables/useApi'
import { useUser } from '@/composables/useUser'
import {
  cleanup,
  holdAnswer,
  stubApi,
  signIn,
  testRouter,
  testUser,
  lazyLoad,
  problem,
} from './helpers/app'
import {
  mountPage,
  resetPageState,
  button,
  hasButton,
  click,
  confirmDialog,
  answerConfirm,
  dialog,
  alerts,
  errorOf,
  escape,
  reloadIsHeldBack,
  toasts,
  row,
  tableRows,
  column,
  labeled,
  valueOf,
  typeInto,
  enterNumber,
  choose,
  header,
  apiCalls,
} from './helpers/page'
import { soon } from '../../../shared/test/web/wait.js'
import type { Deck, DeckSystem } from '@/types'

const system = (deck_system_id: number, name: string, short_name: string): DeckSystem => ({
  deck_system_id,
  name,
  short_name,
  total_cards: 78,
  approved: true,
  submitted_by: null,
})

const deck = (deck_id: number, name: string, overrides: Partial<Deck> = {}): Deck => ({
  deck_id,
  deck_system_id: 1,
  name,
  artist: `Artist ${deck_id}`,
  purchase_url: '',
  additional_cards: 0,
  card_aspect_w: 5,
  card_aspect_h: 8.6,
  approved: true,
  usable: true,
  submitted_by: null,
  system_short_name: 'RWS',
  system_total_cards: 78,
  ...overrides,
})

// Thoth first, so "RWS is the default system" can't pass by being first.
const systems = [system(2, 'Thoth', 'Thoth'), system(1, 'Rider-Waite-Smith', 'RWS')]
const decks = [
  deck(3, 'Thoth Tarot', { deck_system_id: 2, system_short_name: 'Thoth', artist: 'Harris' }),
  deck(1, 'Rider-Waite Tarot', { artist: 'Pamela Colman Smith', additional_cards: 2 }),
  deck(2, 'Celestial Tarot', { artist: 'Kay Steventon', usable: false }),
]
const pending = [deck(9, 'Golden Tarot', { approved: false, usable: false, submitted_by: 7 })]

/** The calls the page makes on load, answered with these lists. */
const loads = (approved: Deck[] = decks, waiting: Deck[] = []) => ({
  'GET /admin/deck-systems': { body: systems },
  'GET /admin/decks': { body: approved },
  'GET /admin/decks/pending': { body: waiting },
})

/** The panel holding the approved-decks table (the submitted decks have their own). */
function approvedTable(): Element {
  const heading = [...document.body.querySelectorAll('h2')].find(
    (h) => h.textContent.trim() === 'Approved Decks',
  )
  const panel = heading?.parentElement?.querySelector(':scope > .settings-panel')
  if (!panel) {
    throw new Error('No approved-decks table')
  }
  return panel
}

describe('admin DecksView', () => {
  beforeEach(() => {
    resetPageState()
    signIn(testUser({ is_admin: true }))
    // A failed call is mirrored to the console by useToasts; keep the run quiet.
    vi.spyOn(console, 'error').mockImplementation(() => {})
    vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(cleanup)

  describe('the lists', () => {
    it('lists the approved decks by ID with their system, card count and status', async () => {
      stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })

      expect(tableRows(approvedTable())).toEqual([
        ['1', 'Rider-Waite Tarot', 'Pamela Colman Smith', 'RWS', '78 + 2', 'Usable', ''],
        ['2', 'Celestial Tarot', 'Kay Steventon', 'RWS', '78', 'Not usable', ''],
        ['3', 'Thoth Tarot', 'Harris', 'Thoth', '78', 'Usable', ''],
      ])
    })

    it('shows no submitted-decks section while nothing awaits approval', async () => {
      stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })

      expect(document.body.textContent).not.toContain('Submitted Decks')
    })

    it('lists submitted decks apart, with a count and who submitted them', async () => {
      stubApi(loads(decks, pending))
      await mountPage(DecksView, { path: '/admin/decks' })

      const heading = [...document.body.querySelectorAll('h2')].find((h) =>
        h.textContent.includes('Submitted Decks'),
      )
      expect(heading?.textContent.replace(/\s+/g, ' ').trim()).toBe('Submitted Decks 1')
      expect([...row('Golden Tarot').cells].map((td) => td.textContent.trim())).toEqual([
        '9',
        'Golden Tarot',
        'Artist 9',
        'RWS',
        '7',
        '',
      ])
      expect(hasButton('Approve', row('Golden Tarot'))).toBe(true)
      expect(column(1, approvedTable())).not.toContain('Golden Tarot')
    })

    it('filters by name, artist or ID as the admin types', async () => {
      stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })
      const search = labeled('Search decks by name, artist, or ID...')

      await typeInto(search, 'celest')
      expect(column(1, approvedTable())).toEqual(['Celestial Tarot'])

      await typeInto(search, 'harris')
      expect(column(1, approvedTable())).toEqual(['Thoth Tarot'])

      await typeInto(search, '1')
      expect(column(1, approvedTable())).toEqual(['Rider-Waite Tarot'])
    })

    it('sorts by a column, and reverses on a second click', async () => {
      stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(header('Name', approvedTable()))
      expect(column(1, approvedTable())).toEqual([
        'Celestial Tarot',
        'Rider-Waite Tarot',
        'Thoth Tarot',
      ])

      await click(header('Name', approvedTable()))
      expect(column(1, approvedTable())).toEqual([
        'Thoth Tarot',
        'Rider-Waite Tarot',
        'Celestial Tarot',
      ])
    })

    it("sorts the card count on the system's cards plus the extra ones", async () => {
      stubApi(
        loads([
          deck(1, 'Big', { system_total_cards: 78, additional_cards: 4 }),
          deck(2, 'Small', { system_total_cards: 22 }),
          deck(3, 'Middle', { system_total_cards: 78 }),
        ]),
      )
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(header('Cards', approvedTable()))

      expect(column(1, approvedTable())).toEqual(['Small', 'Middle', 'Big'])
    })

    it('drops to the login page when the session has expired', async () => {
      const expired = { status: 401, body: problem('Unauthorized') }
      stubApi({
        'GET /admin/deck-systems': expired,
        'GET /admin/decks': expired,
        'GET /admin/decks/pending': expired,
      })
      const { router } = await mountPage(DecksView, { path: '/admin/decks' })

      // The login route's component loads lazily, so the navigation lands a beat later.
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('login'), lazyLoad)
      expect(useUser().currentUser.value).toBeNull()
      expect(toasts()).toEqual([SESSION_ENDED])
    })
  })

  describe('adding a deck', () => {
    it('opens a blank form on the RWS system with a standard card shape', async () => {
      stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(button('Add Deck'))

      expect(dialog('Add Deck')).not.toBeNull()
      expect(valueOf(labeled('Name'))).toBe('')
      expect(labeled('Deck System').textContent.trim()).toBe('Rider-Waite-Smith — 78 cards')
      expect(valueOf(labeled('Additional Cards'))).toBe('0')
      expect(valueOf(labeled('Width'))).toBe('5')
      expect(valueOf(labeled('Height'))).toBe('8.6')
    })

    it('creates the deck from the form, then refreshes both lists and closes', async () => {
      const added = deck(4, 'Wild Unknown', { artist: 'Kim Krans', deck_system_id: 2 })
      const api = stubApi({ ...loads(), 'POST /admin/decks': { status: 201, body: added } })
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Add Deck'))

      await typeInto(labeled('Name'), 'Wild Unknown')
      await typeInto(labeled('Artist'), 'Kim Krans')
      await typeInto(labeled('Purchase URL'), 'https://example.test/wild')
      await choose(labeled('Deck System'), 'Thoth — 78 cards')
      await enterNumber(labeled('Additional Cards'), 2)
      await enterNumber(labeled('Height'), 9)
      api.mockClear()
      await click(button('Create'))

      expect(apiCalls(api)).toEqual([
        [
          'POST',
          '/api/admin/decks',
          {
            name: 'Wild Unknown',
            artist: 'Kim Krans',
            purchase_url: 'https://example.test/wild',
            deck_system_id: 2,
            additional_cards: 2,
            card_aspect_w: 5,
            card_aspect_h: 9,
          },
        ],
        ['GET', '/api/admin/decks'],
        ['GET', '/api/admin/decks/pending'],
      ])
      expect(toasts()).toEqual(['Deck created.'])
      expect(dialog('Add Deck')).toBeNull()
    })

    it("keeps the form open and shows the server's reason when creating fails", async () => {
      const api = stubApi({
        ...loads(),
        'POST /admin/decks': { status: 500, body: problem('Could not create the deck.') },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Add Deck'))
      await typeInto(labeled('Name'), 'Wild Unknown')
      api.mockClear()

      await click(button('Create'))

      expect(apiCalls(api).map(([method, url]) => `${String(method)} ${String(url)}`)).toEqual([
        'POST /api/admin/decks',
      ])
      expect(alerts()).toEqual(['Could not create the deck.'])
      expect(dialog('Add Deck')?.contains(document.body.querySelector('[role="alert"]'))).toBe(true)
      expect(toasts()).toEqual([])
      expect(valueOf(labeled('Name'))).toBe('Wild Unknown')
    })

    it('sends nothing until the deck has a name, and says so beside it', async () => {
      const api = stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Add Deck'))
      api.mockClear()

      await click(button('Create'))

      expect(api).not.toHaveBeenCalled()
      expect(errorOf(labeled('Name'))).toBe('Enter a name for the deck.')
      expect(document.activeElement).toBe(labeled('Name'))

      // Closed and opened again, the form starts clean.
      await click(button('Cancel'))
      await click(button('Add Deck'))
      expect(errorOf(labeled('Name'))).toBeUndefined()
    })

    it('puts a refused value beside its field', async () => {
      stubApi({
        ...loads(),
        'POST /admin/decks': {
          status: 422,
          body: problem('The card aspect must be between 0.1 and 100000.', {
            errors: [
              {
                location: 'body.card_aspect_w',
                message: 'The card aspect must be between 0.1 and 100000.',
              },
            ],
          }),
        },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Add Deck'))
      await typeInto(labeled('Name'), 'Wild Unknown')

      await click(button('Create'))

      expect(errorOf(labeled('Width'))).toBe('The card aspect must be between 0.1 and 100000.')
      expect(errorOf(labeled('Height'))).toBeUndefined()
    })

    it('asks for a deck system when there is none to start from', async () => {
      const api = stubApi({
        ...loads(),
        'GET /admin/deck-systems': { status: 503, body: problem('Busy.') },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      expect(alerts()[0]).toContain("Couldn't load the deck systems. Busy.")
      await click(button('Add Deck'))
      await typeInto(labeled('Name'), 'Wild Unknown')
      api.mockClear()

      await click(button('Create'))

      expect(api).not.toHaveBeenCalled()
      expect(dialog('Add Deck')?.textContent).toContain('Choose a deck system.')
    })

    it('creates one deck however quickly Create is pressed twice', async () => {
      const api = stubApi({ ...loads(), 'POST /admin/decks': { status: 201, body: decks[0] } })
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Add Deck'))
      await typeInto(labeled('Name'), 'Wild Unknown')
      api.mockClear()

      button('Create').click()
      await click(button('Create'))

      expect(apiCalls(api).filter(([method]) => method === 'POST')).toHaveLength(1)
    })

    it('falls back to the first system when there is no RWS', async () => {
      stubApi({ ...loads(), 'GET /admin/deck-systems': { body: [system(2, 'Thoth', 'Thoth')] } })
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(button('Add Deck'))

      expect(labeled('Deck System').textContent.trim()).toBe('Thoth — 78 cards')
    })

    it('closes on Cancel without saving', async () => {
      const api = stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Add Deck'))
      api.mockClear()

      await click(button('Cancel'))

      expect(dialog('Add Deck')).toBeNull()
      expect(api).not.toHaveBeenCalled()
    })
  })

  describe('editing a deck', () => {
    it("opens the deck's details and saves the changes over it", async () => {
      const api = stubApi({
        ...loads(),
        'PATCH /admin/decks/2': { body: { ...decks[2], name: 'Celestial Tarot (2nd ed.)' } },
      })
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(button('Edit', row('Celestial Tarot')))
      expect(dialog('Edit Deck #2')).not.toBeNull()
      expect(valueOf(labeled('Artist'))).toBe('Kay Steventon')

      await typeInto(labeled('Name'), 'Celestial Tarot (2nd ed.)')
      api.mockClear()
      await click(button('Save'))

      expect(apiCalls(api)[0]).toEqual([
        'PATCH',
        '/api/admin/decks/2',
        // Its approval and usable flag are left out: another admin may have
        // changed them since the dialog opened.
        {
          name: 'Celestial Tarot (2nd ed.)',
          artist: 'Kay Steventon',
          purchase_url: '',
          deck_system_id: 1,
          additional_cards: 0,
          card_aspect_w: 5,
          card_aspect_h: 8.6,
        },
      ])
      expect(toasts()).toEqual(['Deck updated.'])
      expect(dialog('Edit Deck #2')).toBeNull()
    })

    it('edits a submitted deck from its own row', async () => {
      stubApi(loads(decks, pending))
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(button('Edit', row('Golden Tarot')))

      expect(dialog('Edit Deck #9')).not.toBeNull()
      expect(valueOf(labeled('Name'))).toBe('Golden Tarot')
    })
  })

  describe('closing the dialog', () => {
    const editing = () => dialog('Edit Deck #2')

    async function openEdited() {
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Edit', row('Celestial Tarot')))
      await typeInto(labeled('Name'), 'Celestial Tarot (2nd ed.)')
    }

    it.each([
      ['Escape', () => escape(editing()!)],
      ['the corner ×', () => click(button('Close', editing()!))],
      ['Cancel', () => click(button('Cancel', editing()!))],
    ])('asks before %s drops an edit', async (_how, close) => {
      stubApi(loads())
      await openEdited()

      await close()
      expect(confirmDialog()?.textContent).toContain(
        "Your changes to this deck haven't been saved and will be lost.",
      )
      await answerConfirm('cancel')
      expect(valueOf(labeled('Name'))).toBe('Celestial Tarot (2nd ed.)')

      await close()
      await answerConfirm('confirm')
      expect(editing()).toBeNull()
    })

    it('asks nothing when nothing was changed', async () => {
      stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Edit', row('Celestial Tarot')))
      expect(reloadIsHeldBack()).toBe(false)

      await escape(editing()!)

      expect(confirmDialog()).toBeNull()
      expect(editing()).toBeNull()
    })

    it('asks before the page is left with an edit open', async () => {
      stubApi(loads())
      const router = testRouter()
      await mountPage(RouterView, { router, path: '/admin/decks' })
      await soon(() => expect(hasButton('Add Deck')).toBe(true))
      await click(button('Edit', row('Celestial Tarot')))
      await typeInto(labeled('Name'), 'Celestial Tarot (2nd ed.)')
      expect(reloadIsHeldBack()).toBe(true)

      const leaving = router.push('/admin/users')
      await soon(() => expect(confirmDialog()).not.toBeNull())
      await answerConfirm('cancel')
      await leaving

      expect(router.currentRoute.value.name).toBe('admin-decks')
      expect(valueOf(labeled('Name'))).toBe('Celestial Tarot (2nd ed.)')
    })

    it('stays open until its save is answered, so the answer closes no other', async () => {
      const api = stubApi({ ...loads(), 'PATCH /admin/decks/2': { body: decks[2] } })
      await openEdited()
      const release = holdAnswer(api, 'PATCH /admin/decks/2')

      await click(button('Save'))
      expect(button('Cancel').disabled).toBe(true)
      await escape(editing()!)
      expect(editing()).not.toBeNull()
      expect(confirmDialog()).toBeNull()

      release()
      await soon(() => expect(editing()).toBeNull())
      await click(button('Edit', row('Thoth Tarot')))
      await typeInto(labeled('Name'), 'Thoth, 2nd ed.')

      expect(dialog('Edit Deck #3')).not.toBeNull()
      expect(valueOf(labeled('Name'))).toBe('Thoth, 2nd ed.')
    })

    it('keeps the form when the session has ended, and says how to save it', async () => {
      stubApi({
        ...loads(),
        'PATCH /admin/decks/2': { status: 401, body: problem('Unauthorized') },
      })
      await openEdited()

      await click(button('Save'))

      expect(alerts()).toEqual([
        'Your session has ended. Sign in again in another tab, then try again.',
      ])
      expect(valueOf(labeled('Name'))).toBe('Celestial Tarot (2nd ed.)')
      expect(useUser().currentUser.value).not.toBeNull()
    })
  })

  describe('row actions', () => {
    it('asks before deleting, and deletes nothing on Cancel', async () => {
      const api = stubApi(loads())
      await mountPage(DecksView, { path: '/admin/decks' })
      api.mockClear()

      await click(button('Delete', row('Celestial Tarot')))
      expect(confirmDialog()?.textContent).toContain(
        'Delete "Celestial Tarot"? This also deletes every special card for this deck and cannot be undone.',
      )

      await answerConfirm('cancel')
      expect(api).not.toHaveBeenCalled()
      expect(confirmDialog()).toBeNull()
    })

    it('deletes on confirmation and refreshes the lists', async () => {
      const remaining = decks.filter((d) => d.deck_id !== 2)
      let deleted = false
      const api = stubApi({
        ...loads(),
        'GET /admin/decks': () => ({ body: deleted ? remaining : decks }),
        'DELETE /admin/decks/2': () => {
          deleted = true
          return { status: 204 }
        },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Delete', row('Celestial Tarot')))
      api.mockClear()

      await answerConfirm('confirm')

      expect(apiCalls(api)).toEqual([
        ['DELETE', '/api/admin/decks/2'],
        ['GET', '/api/admin/decks'],
        ['GET', '/api/admin/decks/pending'],
      ])
      expect(toasts()).toEqual(['Deck deleted.'])
      expect(column(1, approvedTable())).toEqual(['Rider-Waite Tarot', 'Thoth Tarot'])
    })

    it('keeps the deck listed when the delete fails', async () => {
      stubApi({
        ...loads(),
        'DELETE /admin/decks/2': { status: 500, body: problem('Failed to delete deck.') },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      await click(button('Delete', row('Celestial Tarot')))

      await answerConfirm('confirm')

      expect(toasts()).toEqual(['Failed to delete deck.'])
      expect(column(1, approvedTable())).toContain('Celestial Tarot')
    })

    it('approves a submitted deck and moves it into the approved list', async () => {
      const approved = { ...pending[0], approved: true }
      let done = false
      const api = stubApi({
        ...loads(),
        'GET /admin/decks': () => ({ body: done ? [...decks, approved] : decks }),
        'GET /admin/decks/pending': () => ({ body: done ? [] : pending }),
        'POST /admin/decks/9/approve': () => {
          done = true
          return { body: approved }
        },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      api.mockClear()

      await click(button('Approve', row('Golden Tarot')))

      expect(apiCalls(api)[0]).toEqual(['POST', '/api/admin/decks/9/approve', {}])
      expect(toasts()).toEqual(['Deck approved.'])
      expect(document.body.textContent).not.toContain('Submitted Decks')
      expect(column(1, approvedTable())).toContain('Golden Tarot')
    })

    it('marks a usable deck unusable, and an unusable one usable', async () => {
      const api = stubApi({
        ...loads(),
        'PATCH /admin/decks/1': { body: { ...decks[1], usable: false } },
        'PATCH /admin/decks/2': { body: { ...decks[2], usable: true } },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      api.mockClear()

      await click(button('Mark as not usable', row('Rider-Waite Tarot')))
      await click(button('Mark as usable', row('Celestial Tarot')))

      expect(apiCalls(api)).toEqual([
        ['PATCH', '/api/admin/decks/1', { usable: false }],
        ['GET', '/api/admin/decks'],
        ['PATCH', '/api/admin/decks/2', { usable: true }],
        ['GET', '/api/admin/decks'],
      ])
      expect(toasts()).toEqual(['Deck marked unusable.', 'Deck marked usable.'])
    })
  })

  describe('web images', () => {
    it("generates one deck's images and reports what was done", async () => {
      const api = stubApi({
        ...loads(),
        'POST /admin/decks/1/images': {
          body: { deck_id: 1, generated: 80, skipped: 0, failed: 0 },
        },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      api.mockClear()

      await click(button('Generate web images', row('Rider-Waite Tarot')))

      expect(apiCalls(api)).toEqual([['POST', '/api/admin/decks/1/images', {}]])
      expect(toasts()).toEqual(['"Rider-Waite Tarot": 80 card(s) processed, 0 already current.'])
    })

    it('warns when some cards could not be generated', async () => {
      stubApi({
        ...loads(),
        'POST /admin/decks/1/images': {
          body: { deck_id: 1, generated: 78, skipped: 0, failed: 2 },
        },
      })
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(button('Generate web images', row('Rider-Waite Tarot')))

      expect(toasts()).toEqual([
        '"Rider-Waite Tarot": 78 card(s) processed, 0 already current, 2 failed (unreadable scan or unwritable folder).',
      ])
    })

    it('makes the images of two decks at a time, each with its own spinner', async () => {
      const done = { generated: 78, skipped: 0, failed: 0 }
      const api = stubApi({
        ...loads(),
        'POST /admin/decks/1/images': { body: done },
        'POST /admin/decks/2/images': { body: done },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      const release = holdAnswer(api, 'POST /admin/decks/1/images')
      const generate = (name: string) => button('Generate web images', row(name))

      await click(generate('Rider-Waite Tarot'))
      await click(generate('Celestial Tarot'))

      expect(generate('Celestial Tarot').disabled).toBe(false)
      expect(generate('Rider-Waite Tarot').disabled).toBe(true)

      release()
      await soon(() => expect(generate('Rider-Waite Tarot').disabled).toBe(false))
    })

    it('makes every deck’s images, one deck a request, and shows how far it has got', async () => {
      const answer = (generated: number, skipped: number) => ({
        body: { generated, skipped, failed: 0 },
      })
      const api = stubApi({
        ...loads(),
        'POST /admin/decks/3/images': answer(4, 74),
        'POST /admin/decks/1/images': answer(8, 72),
        'POST /admin/decks/2/images': answer(0, 78),
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      const release = holdAnswer(api, 'POST /admin/decks/1/images')
      api.mockClear()

      await click(button('Generate All Web Images'))

      const status = () => document.body.querySelector('[role="status"]')?.textContent
      expect(status()).toContain('1 of 3 decks done')
      expect(button('Generate All Web Images').disabled).toBe(true)

      release()
      await soon(() =>
        expect(toasts()).toEqual(['3 of 3 deck(s): 12 card(s) processed, 224 already current.']),
      )
      expect(status()).toBeUndefined()
      expect(apiCalls(api)).toEqual([
        ['POST', '/api/admin/decks/3/images', {}],
        ['POST', '/api/admin/decks/1/images', {}],
        ['POST', '/api/admin/decks/2/images', {}],
      ])
    })

    it('carries on past a deck that fails, and names it', async () => {
      stubApi({
        ...loads(),
        'POST /admin/decks/3/images': { status: 500, body: problem('Out of space.') },
        'POST /admin/decks/1/images': { body: { generated: 80, skipped: 0, failed: 0 } },
        'POST /admin/decks/2/images': { body: { generated: 77, skipped: 0, failed: 1 } },
      })
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(button('Generate All Web Images'))

      expect(toasts()).toEqual([
        '2 of 3 deck(s): 157 card(s) processed, 0 already current, 1 failed (unreadable scan or ' +
          'unwritable folder). "Thoth Tarot" wasn\'t finished: Out of space.',
      ])
    })

    it('stops when the session has ended, as every later deck would be refused', async () => {
      const api = stubApi({
        ...loads(),
        'POST /admin/decks/3/images': { status: 401, body: problem('Unauthorized') },
      })
      await mountPage(DecksView, { path: '/admin/decks' })
      api.mockClear()

      await click(button('Generate All Web Images'))

      expect(apiCalls(api)).toHaveLength(1)
      expect(toasts()[0]).toContain('"Thoth Tarot" wasn\'t finished: Your session has ended.')
      expect(button('Generate All Web Images').disabled).toBe(false)
    })

    it('carries on when another page is opened, and shows it again on the way back', async () => {
      const done = { body: { generated: 78, skipped: 0, failed: 0 } }
      const api = stubApi({
        ...loads(),
        'POST /admin/decks/3/images': done,
        'POST /admin/decks/1/images': done,
        'POST /admin/decks/2/images': done,
      })
      const first = await mountPage(DecksView, { path: '/admin/decks' })
      const release = holdAnswer(api, 'POST /admin/decks/1/images')
      await click(button('Generate All Web Images'))

      first.wrapper.unmount()
      await mountPage(DecksView, { path: '/admin/decks' })
      expect(document.body.querySelector('[role="status"]')?.textContent).toContain(
        '1 of 3 decks done',
      )

      release()
      await soon(() => expect(toasts()[0]).toContain('3 of 3 deck(s): 234 card(s) processed'))
      expect(apiCalls(api).filter(([method]) => method === 'POST')).toHaveLength(3)
    })

    it("shows the server's reason when generating fails", async () => {
      stubApi({
        ...loads(),
        'POST /admin/decks/1/images': { status: 422, body: problem('Deck has no scans.') },
      })
      await mountPage(DecksView, { path: '/admin/decks' })

      await click(button('Generate web images', row('Rider-Waite Tarot')))

      expect(toasts()).toEqual(['Deck has no scans.'])
    })
  })
})
