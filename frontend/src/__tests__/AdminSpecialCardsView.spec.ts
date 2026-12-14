import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { RouterView } from 'vue-router'
import SpecialCardsView from '@/views/admin/SpecialCardsView.vue'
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
  click,
  confirmDialog,
  answerConfirm,
  dialog,
  alerts,
  errorOf,
  escape,
  hasButton,
  toasts,
  row,
  tableRows,
  column,
  header,
  labeled,
  valueOf,
  typeInto,
  enterNumber,
  choose,
  optionsOf,
  apiCalls,
} from './helpers/page'
import { soon } from '../../../shared/test/web/wait.js'
import type { Deck, SpecialCard } from '@/types'

const deck = (deck_id: number, name: string, system_short_name = 'RWS'): Deck => ({
  deck_id,
  deck_system_id: 1,
  name,
  artist: `Artist ${deck_id}`,
  purchase_url: '',
  additional_cards: 2,
  card_aspect_w: 5,
  card_aspect_h: 8.6,
  approved: true,
  usable: true,
  submitted_by: null,
  system_short_name,
  system_total_cards: 78,
})

const special = (deck_id: number, card_id: number, name: string): SpecialCard => ({
  deck_id,
  card_id,
  name,
  keywords: null,
  meaning: null,
  advice: null,
  keywords_reversed: null,
  meaning_reversed: null,
  advice_reversed: null,
})

const decks = [deck(1, 'Wild Unknown'), deck(2, 'Celestial Tarot', 'Thoth')]
const wildCards = [special(1, 79, 'The Seeker'), special(1, 80, 'Wildcard')]
const celestialCards = [special(2, 79, 'The Comet')]

/** The calls the page makes on load: the decks, then each deck's special cards. */
const loads = (one: SpecialCard[] = wildCards, two: SpecialCard[] = celestialCards) => ({
  'GET /admin/decks': { body: decks },
  'GET /admin/decks/1/special-cards': { body: one },
  'GET /admin/decks/2/special-cards': { body: two },
})

const cardNames = () => column(3)

describe('admin SpecialCardsView', () => {
  beforeEach(() => {
    resetPageState()
    signIn(testUser({ is_admin: true }))
    // A failed call is mirrored to the console by useToasts; keep the run quiet.
    vi.spyOn(console, 'error').mockImplementation(() => {})
    // Most tests mount the page outside a RouterView, where its leave guard has
    // no route to watch; vue-router warns about that.
    vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(cleanup)

  describe('the list', () => {
    it("lists every deck's special cards, by deck, with the deck's system", async () => {
      const api = stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })

      expect(apiCalls(api)).toEqual([
        ['GET', '/api/admin/decks'],
        ['GET', '/api/admin/decks/1/special-cards'],
        ['GET', '/api/admin/decks/2/special-cards'],
      ])
      expect(tableRows()).toEqual([
        ['Celestial Tarot', 'Thoth', '79', 'The Comet', ''],
        ['Wild Unknown', 'RWS', '79', 'The Seeker', ''],
        ['Wild Unknown', 'RWS', '80', 'Wildcard', ''],
      ])
    })

    it('says so when no deck has special cards', async () => {
      stubApi(loads([], []))
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })

      expect(tableRows()).toEqual([])
      expect(document.body.textContent).toContain(
        'No special cards yet. Click "Add Special Card" to create one.',
      )
    })

    it('says so when nothing matches a search', async () => {
      stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })

      await typeInto(labeled('Search'), 'zzz')

      expect(document.body.textContent).toContain('No special cards found.')
    })

    it('lists what it can when some decks fail, names them once, and tries again', async () => {
      let up = false
      const busy = { status: 500, body: problem('The database is busy.') }
      stubApi({
        ...loads([]),
        'GET /admin/decks/2/special-cards': () => (up ? { body: celestialCards } : busy),
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })

      expect(alerts()).toEqual([
        "Couldn't load the special cards. Those of Celestial Tarot may be missing or out of date. " +
          'The database is busy. Try again',
      ])
      expect(toasts()).toEqual([])
      // Not knowing about a deck isn't knowing there are none.
      expect(document.body.textContent).not.toContain('No special cards')

      up = true
      await click(button('Try again'))
      expect(alerts()).toEqual([])
      expect(cardNames()).toEqual(['The Comet'])
    })

    it('keeps every row when the reload after a change fails', async () => {
      let up = true
      const busy = { status: 500, body: problem('Busy.') }
      stubApi({
        'GET /admin/decks': { body: decks },
        'GET /admin/decks/1/special-cards': () => (up ? { body: wildCards } : busy),
        'GET /admin/decks/2/special-cards': () => (up ? { body: celestialCards } : busy),
        'PUT /admin/decks/1/special-cards/80': (body) => {
          up = false
          return { body }
        },
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Edit', row('Wildcard')))
      await typeInto(labeled('Advice'), 'Trust the unexpected.')

      await click(button('Save'))

      expect(toasts()).toEqual(['Special card updated.'])
      expect(alerts()[0]).toContain('Those of Wild Unknown and Celestial Tarot may be missing')
      expect(cardNames()).toEqual(['The Comet', 'The Seeker', 'Wildcard'])
    })

    it('narrows the list to one deck, and back to all', async () => {
      const api = stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      const filter = labeled('Filter by Deck')
      expect(await optionsOf(filter)).toEqual(['All Decks', 'Wild Unknown', 'Celestial Tarot'])
      api.mockClear()

      await choose(filter, 'Celestial Tarot')
      expect(cardNames()).toEqual(['The Comet'])

      await choose(filter, 'All Decks')
      expect(cardNames()).toEqual(['The Comet', 'The Seeker', 'Wildcard'])
      expect(api).not.toHaveBeenCalled()
    })

    it('searches by card name, card ID or deck name', async () => {
      stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      const search = labeled('Search')

      await typeInto(search, 'seek')
      expect(cardNames()).toEqual(['The Seeker'])

      await typeInto(search, '80')
      expect(cardNames()).toEqual(['Wildcard'])

      await typeInto(search, 'celestial')
      expect(cardNames()).toEqual(['The Comet'])
    })

    it('sorts by a column, and reverses on a second click', async () => {
      stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })

      await click(header('Name'))
      expect(cardNames()).toEqual(['The Comet', 'The Seeker', 'Wildcard'])

      await click(header('Card ID'))
      await click(header('Card ID'))
      expect(column(2)).toEqual(['80', '79', '79'])
    })

    it('drops to the login page when the session has expired', async () => {
      stubApi({ 'GET /admin/decks': { status: 401, body: problem('Unauthorized') } })
      const { router } = await mountPage(SpecialCardsView, { path: '/admin/special-cards' })

      // The login route's component loads lazily, so the navigation lands a beat later.
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('login'), lazyLoad)
      expect(useUser().currentUser.value).toBeNull()
    })
  })

  describe('adding a card', () => {
    it('opens a blank form on the first deck', async () => {
      stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })

      await click(button('Add Special Card'))

      expect(dialog('Add Special Card')).not.toBeNull()
      expect(labeled('Deck').textContent.trim()).toBe('Wild Unknown')
      expect(valueOf(labeled('Name'))).toBe('')
    })

    it('opens on the deck the list is narrowed to', async () => {
      stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await choose(labeled('Filter by Deck'), 'Celestial Tarot')

      await click(button('Add Special Card'))

      expect(labeled('Deck').textContent.trim()).toBe('Celestial Tarot')
    })

    it('creates the card under the chosen deck, then reloads and closes', async () => {
      const api = stubApi({
        ...loads(),
        'POST /admin/decks/2/special-cards': (body) => ({ status: 201, body }),
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Add Special Card'))

      await choose(labeled('Deck'), 'Celestial Tarot')
      await enterNumber(labeled('Card ID'), 80)
      await typeInto(labeled('Name'), 'The Eclipse')
      await typeInto(labeled('Keywords'), 'shadow, hidden')
      await typeInto(labeled('Meaning (Reversed)'), 'Clarity returns.')
      api.mockClear()
      await click(button('Create'))

      expect(apiCalls(api)).toEqual([
        [
          'POST',
          '/api/admin/decks/2/special-cards',
          {
            deck_id: 2,
            card_id: 80,
            name: 'The Eclipse',
            keywords: 'shadow, hidden',
            meaning: null,
            advice: null,
            keywords_reversed: null,
            meaning_reversed: 'Clarity returns.',
            advice_reversed: null,
          },
        ],
        ['GET', '/api/admin/decks'],
        ['GET', '/api/admin/decks/1/special-cards'],
        ['GET', '/api/admin/decks/2/special-cards'],
      ])
      expect(toasts()).toEqual(['Special card created.'])
      expect(dialog('Add Special Card')).toBeNull()
    })

    it('asks for a deck when there is none to put the card in', async () => {
      const api = stubApi({ 'GET /admin/decks': { body: [] } })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Add Special Card'))
      api.mockClear()

      await click(button('Create'))

      expect(dialog('Add Special Card')?.textContent).toContain(
        'Choose the deck this card belongs to.',
      )
      expect(api).not.toHaveBeenCalled()
    })

    it('sends nothing without a card ID and a name, and says so beside each', async () => {
      const api = stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Add Special Card'))
      api.mockClear()

      await click(button('Create'))

      expect(api).not.toHaveBeenCalled()
      expect(errorOf(labeled('Card ID'))).toBe('Enter a card ID.')
      expect(errorOf(labeled('Name'))).toBe('Enter a name for the card.')
      expect(document.activeElement).toBe(labeled('Card ID'))
    })

    it('puts a refused value beside its field', async () => {
      stubApi({
        ...loads(),
        'POST /admin/decks/1/special-cards': {
          status: 422,
          body: problem('That card ID belongs to the deck system.', {
            errors: [
              { location: 'body.card_id', message: 'That card ID belongs to the deck system.' },
            ],
          }),
        },
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Add Special Card'))
      await enterNumber(labeled('Card ID'), 5)
      await typeInto(labeled('Name'), 'Duplicate')

      await click(button('Create'))

      expect(errorOf(labeled('Card ID'))).toBe('That card ID belongs to the deck system.')
      expect(toasts()).toEqual([])
    })

    it('creates one card however quickly Create is pressed twice', async () => {
      const api = stubApi({
        ...loads(),
        'POST /admin/decks/1/special-cards': (body) => ({ status: 201, body }),
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Add Special Card'))
      await enterNumber(labeled('Card ID'), 81)
      await typeInto(labeled('Name'), 'The Eclipse')
      api.mockClear()

      button('Create').click()
      await click(button('Create'))

      expect(apiCalls(api).filter(([method]) => method === 'POST')).toHaveLength(1)
    })

    it("keeps the form open and shows the server's reason when creating fails", async () => {
      stubApi({
        ...loads(),
        'POST /admin/decks/1/special-cards': {
          status: 500,
          body: problem('Card ID 79 is taken.'),
        },
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Add Special Card'))
      await enterNumber(labeled('Card ID'), 79)
      await typeInto(labeled('Name'), 'Duplicate')

      await click(button('Create'))

      expect(alerts()).toEqual(['Card ID 79 is taken.'])
      expect(toasts()).toEqual([])
      expect(valueOf(labeled('Name'))).toBe('Duplicate')
    })

    it('keeps the other decks listed after saving while narrowed to one deck', async () => {
      const added = special(2, 80, 'The Eclipse')
      let saved = false
      stubApi({
        ...loads(),
        'GET /admin/decks/2/special-cards': () => ({
          body: saved ? [...celestialCards, added] : celestialCards,
        }),
        'POST /admin/decks/2/special-cards': () => {
          saved = true
          return { status: 201, body: added }
        },
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      const filter = labeled('Filter by Deck')
      await choose(filter, 'Celestial Tarot')
      await click(button('Add Special Card'))
      await enterNumber(labeled('Card ID'), 80)
      await typeInto(labeled('Name'), 'The Eclipse')
      await click(button('Create'))

      expect(cardNames()).toEqual(['The Comet', 'The Eclipse'])

      await choose(filter, 'All Decks')
      expect(cardNames()).toEqual(['The Comet', 'The Eclipse', 'The Seeker', 'Wildcard'])
    })
  })

  describe('editing a card', () => {
    it("opens the card's details with its deck and ID fixed, and saves over it", async () => {
      const api = stubApi({
        ...loads(),
        'PUT /admin/decks/1/special-cards/80': (body) => ({ body }),
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })

      await click(button('Edit', row('Wildcard')))
      expect(dialog('Edit Special Card')).not.toBeNull()
      expect(labeled('Deck').hasAttribute('disabled')).toBe(true)
      expect(valueOf(labeled('Card ID'))).toBe('80')
      expect(labeled('Card ID').hasAttribute('disabled')).toBe(true)

      await typeInto(labeled('Advice'), 'Trust the unexpected.')
      api.mockClear()
      await click(button('Save'))

      expect(apiCalls(api)[0]).toEqual([
        'PUT',
        '/api/admin/decks/1/special-cards/80',
        { ...wildCards[1], advice: 'Trust the unexpected.' },
      ])
      expect(toasts()).toEqual(['Special card updated.'])
      expect(dialog('Edit Special Card')).toBeNull()
    })

    it('closes on Cancel without saving', async () => {
      const api = stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Edit', row('Wildcard')))
      api.mockClear()

      await click(button('Cancel'))

      expect(dialog('Edit Special Card')).toBeNull()
      expect(api).not.toHaveBeenCalled()
    })
  })

  describe('closing the dialog', () => {
    const editing = () => dialog('Edit Special Card')

    it.each([
      ['Escape', () => escape(editing()!)],
      ['Cancel', () => click(button('Cancel', editing()!))],
    ])('asks before %s drops an edit', async (_how, close) => {
      stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Edit', row('Wildcard')))
      await typeInto(labeled('Meaning'), 'Anything goes.')

      await close()
      expect(confirmDialog()?.textContent).toContain(
        "Your changes to this card haven't been saved and will be lost.",
      )
      await answerConfirm('cancel')
      expect(valueOf(labeled('Meaning'))).toBe('Anything goes.')

      await close()
      await answerConfirm('confirm')
      expect(editing()).toBeNull()
    })

    it('asks before the page is left with an edit open', async () => {
      stubApi(loads())
      const router = testRouter()
      await mountPage(RouterView, { router, path: '/admin/special-cards' })
      await soon(() => expect(hasButton('Add Special Card')).toBe(true))
      await click(button('Edit', row('Wildcard')))
      await typeInto(labeled('Meaning'), 'Anything goes.')

      const leaving = router.push('/admin/users')
      await soon(() => expect(confirmDialog()).not.toBeNull())
      await answerConfirm('cancel')
      await leaving

      expect(router.currentRoute.value.name).toBe('admin-special-cards')
    })

    it('stays open until its save is answered, so the answer closes no other', async () => {
      const api = stubApi({
        ...loads(),
        'PUT /admin/decks/1/special-cards/80': (body) => ({ body }),
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Edit', row('Wildcard')))
      await typeInto(labeled('Meaning'), 'Anything goes.')
      const release = holdAnswer(api, 'PUT /admin/decks/1/special-cards/80')

      await click(button('Save'))
      expect(button('Cancel').disabled).toBe(true)
      await escape(editing()!)
      expect(editing()).not.toBeNull()
      expect(confirmDialog()).toBeNull()

      release()
      await soon(() => expect(editing()).toBeNull())
    })
  })

  describe('deleting a card', () => {
    it('asks first, naming the card and its deck, and deletes nothing on Cancel', async () => {
      const api = stubApi(loads())
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      api.mockClear()

      await click(button('Delete', row('The Comet')))
      expect(confirmDialog()?.textContent).toContain(
        'Delete "The Comet" (Card ID 79) from Celestial Tarot? This cannot be undone.',
      )

      await answerConfirm('cancel')
      expect(api).not.toHaveBeenCalled()
    })

    it('deletes on confirmation and reloads the list', async () => {
      let deleted = false
      const api = stubApi({
        ...loads(),
        'GET /admin/decks/2/special-cards': () => ({ body: deleted ? [] : celestialCards }),
        'DELETE /admin/decks/2/special-cards/79': () => {
          deleted = true
          return { status: 204 }
        },
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Delete', row('The Comet')))
      api.mockClear()

      await answerConfirm('confirm')

      expect(apiCalls(api)[0]).toEqual(['DELETE', '/api/admin/decks/2/special-cards/79'])
      expect(toasts()).toEqual(['Special card deleted.'])
      expect(cardNames()).toEqual(['The Seeker', 'Wildcard'])
    })

    it('keeps the card listed when the delete fails', async () => {
      stubApi({
        ...loads(),
        'DELETE /admin/decks/2/special-cards/79': {
          status: 500,
          body: problem('Failed to delete special card.'),
        },
      })
      await mountPage(SpecialCardsView, { path: '/admin/special-cards' })
      await click(button('Delete', row('The Comet')))

      await answerConfirm('confirm')

      expect(toasts()).toEqual(['Failed to delete special card.'])
      expect(cardNames()).toContain('The Comet')
    })
  })
})
