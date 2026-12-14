import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { RouterView } from 'vue-router'
import SubmitDeckView from '@/views/SubmitDeckView.vue'
import { NETWORK_ERROR_MESSAGE } from '@/composables/apiClient'
import { cleanup, holdAnswer, stubApi, signIn, testRouter, testUser, problem } from './helpers/app'
import {
  mountPage,
  resetPageState,
  button,
  hasButton,
  alerts,
  answerConfirm,
  confirmDialog,
  enterNumber,
  errorOf,
  reloadIsHeldBack,
  click,
  toasts,
  labeled,
  typeInto,
  choose,
  apiCalls,
} from './helpers/page'
import { soon } from '../../../shared/test/web/wait.js'
import type { DeckSystem } from '@/types'

const system = (deck_system_id: number, name: string, short_name: string): DeckSystem => ({
  deck_system_id,
  name,
  short_name,
  total_cards: 78,
  approved: true,
  submitted_by: null,
})

// RWS second, so "RWS is the default system" can't pass by being first.
const systems = [system(2, 'Thoth', 'Thoth'), system(1, 'Rider-Waite-Smith', 'RWS')]

async function fillRequired(): Promise<void> {
  await typeInto(labeled('Deck Name'), '  Wild Unknown  ')
  await typeInto(labeled('Artist'), ' Kim Krans ')
}

describe('SubmitDeckView', () => {
  beforeEach(() => {
    resetPageState()
    signIn(testUser())
    // Most tests mount the page outside a RouterView, where its leave guard has
    // no route to watch; vue-router warns about that.
    vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(cleanup)

  it('asks a signed-out visitor to log in, returning them here after', async () => {
    signIn(null)
    stubApi({ 'GET /deck-systems': { body: systems } })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })

    expect(document.body.textContent).toContain('You must be logged in to submit a deck.')
    const link = [...document.body.querySelectorAll('a')].find(
      (a) => a.textContent.trim() === 'logged in',
    )
    expect(link?.getAttribute('href')).toBe('/login?redirect=/submit-deck')
    expect(hasButton('Submit Deck')).toBe(false)
  })

  it('offers the approved deck systems and starts on RWS', async () => {
    stubApi({ 'GET /deck-systems': { body: systems } })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })

    expect(labeled('Deck System').textContent.trim()).toBe('Rider-Waite-Smith — 78 cards')
  })

  it('starts on the first system when there is no RWS', async () => {
    stubApi({ 'GET /deck-systems': { body: [system(2, 'Thoth', 'Thoth')] } })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })

    expect(labeled('Deck System').textContent.trim()).toBe('Thoth — 78 cards')
  })

  it("says so when the deck systems can't be loaded, and tries again", async () => {
    let up = false
    stubApi({
      'GET /deck-systems': () =>
        up ? { body: systems } : { status: 500, body: problem('Database error') },
    })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })
    await fillRequired()

    expect(alerts()).toEqual(["Couldn't load the deck systems. Database error Try again"])

    up = true
    await click(button('Try again'))

    expect(alerts()).toEqual([])
    expect(labeled('Deck System').textContent.trim()).toBe('Rider-Waite-Smith — 78 cards')
    expect(labeled('Artist')).toHaveProperty('value', ' Kim Krans ')
  })

  it('says what is missing beside its field before sending anything', async () => {
    const api = stubApi({ 'GET /deck-systems': { body: systems } })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })
    api.mockClear()

    await click(button('Submit Deck'))
    expect(errorOf(labeled('Deck Name'))).toBe('Enter the name of the deck.')
    expect(document.activeElement).toBe(labeled('Deck Name'))

    await typeInto(labeled('Deck Name'), 'Wild Unknown')
    await typeInto(labeled('Artist'), '   ')
    await click(button('Submit Deck'))
    expect(errorOf(labeled('Deck Name'))).toBeUndefined()
    expect(errorOf(labeled('Artist'))).toBe('Enter the artist of the deck.')
    expect(document.activeElement).toBe(labeled('Artist'))
    expect(api).not.toHaveBeenCalled()
  })

  it('requires a deck system when none could be offered', async () => {
    const api = stubApi({ 'GET /deck-systems': { body: [] } })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })
    api.mockClear()

    await fillRequired()
    await click(button('Submit Deck'))

    expect(alerts()).toEqual(['Choose a deck system.'])
    expect(api).not.toHaveBeenCalled()
  })

  it('puts a refused value beside its field', async () => {
    stubApi({
      'GET /deck-systems': { body: systems },
      'POST /decks': {
        status: 422,
        body: problem('Purchase URL must be at most 2000 characters.', {
          errors: [
            {
              location: 'body.purchase_url',
              message: 'Purchase URL must be at most 2000 characters.',
            },
          ],
        }),
      },
    })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })

    await fillRequired()
    await click(button('Submit Deck'))

    expect(errorOf(labeled('Purchase URL (optional)'))).toBe(
      'Purchase URL must be at most 2000 characters.',
    )
    expect(alerts()).toHaveLength(1)
  })

  it('sends one submission however quickly the button is pressed twice', async () => {
    const api = stubApi({
      'GET /deck-systems': { body: systems },
      'POST /decks': { status: 201, body: {} },
    })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })
    await fillRequired()
    api.mockClear()

    button('Submit Deck').click()
    await click(button('Submit Deck'))

    expect(apiCalls(api)).toHaveLength(1)
  })

  it('never sends a number of cards that was only half typed', async () => {
    const api = stubApi({
      'GET /deck-systems': { body: systems },
      'POST /decks': { status: 201, body: {} },
    })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })
    await fillRequired()
    await enterNumber(labeled('Additional Cards (optional)'), 4)
    await enterNumber(labeled('Additional Cards (optional)'), '')
    api.mockClear()

    await click(button('Submit Deck'))

    expect(apiCalls(api)[0]?.[2]).toMatchObject({ additional_cards: 4 })
  })

  it('asks before a half-typed deck is left, and not once it is sent', async () => {
    const api = stubApi({
      'GET /deck-systems': { body: systems },
      'POST /decks': { status: 201, body: {} },
    })
    const router = testRouter()
    await mountPage(RouterView, { router, path: '/submit-deck' })
    await soon(() => expect(hasButton('Submit Deck')).toBe(true))
    expect(reloadIsHeldBack()).toBe(false)

    await fillRequired()
    expect(reloadIsHeldBack()).toBe(true)
    const leaving = router.push('/submit-deck-system')
    await soon(() => expect(confirmDialog()).not.toBeNull())
    expect(confirmDialog()?.textContent).toContain("This deck hasn't been submitted")
    await answerConfirm('cancel')
    await leaving
    expect(router.currentRoute.value.name).toBe('submit-deck')

    const release = holdAnswer(api, 'POST /decks')
    await click(button('Submit Deck'))
    release()
    await soon(() => expect(hasButton('Submit Deck')).toBe(false))
    expect(reloadIsHeldBack()).toBe(false)
  })

  it('sends the trimmed deck for review and thanks the submitter', async () => {
    const api = stubApi({
      'GET /deck-systems': { body: systems },
      'POST /decks': { status: 201, body: {} },
    })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })

    await fillRequired()
    await choose(labeled('Deck System'), 'Thoth — 78 cards')
    await enterNumber(labeled('Additional Cards (optional)'), 2)
    await typeInto(labeled('Purchase URL (optional)'), ' https://example.test/wild ')
    api.mockClear()
    await click(button('Submit Deck'))

    expect(apiCalls(api)).toEqual([
      [
        'POST',
        '/api/decks',
        {
          name: 'Wild Unknown',
          artist: 'Kim Krans',
          purchase_url: 'https://example.test/wild',
          deck_system_id: 2,
          additional_cards: 2,
        },
      ],
    ])
    expect(document.body.textContent).toContain(
      'Thank you! Your deck submission has been received and will be reviewed by an admin.',
    )
    expect(toasts()).toEqual(['Deck submitted! It will be reviewed by an admin.'])
    expect(hasButton('Submit Deck')).toBe(false)
  })

  it("keeps the form and shows the server's reason when the submission is refused", async () => {
    stubApi({
      'GET /deck-systems': { body: systems },
      'POST /decks': { status: 429, body: problem('Too many submissions. Try again later.') },
    })
    await mountPage(SubmitDeckView, { path: '/submit-deck' })

    await fillRequired()
    await click(button('Submit Deck'))

    expect(alerts()).toEqual(['Too many submissions. Try again later.'])
    expect(hasButton('Submit Deck')).toBe(true)
    expect(toasts()).toEqual([])
  })

  it('says the network is down when the submission never arrives', async () => {
    const fetch = vi.fn(async (input: string) => {
      if (input === '/api/deck-systems') {
        return new Response(JSON.stringify(systems), {
          headers: { 'Content-Type': 'application/json' },
        })
      }
      throw new TypeError('Failed to fetch')
    })
    vi.stubGlobal('fetch', fetch)
    await mountPage(SubmitDeckView, { path: '/submit-deck' })

    await fillRequired()
    await click(button('Submit Deck'))

    expect(alerts()).toEqual([NETWORK_ERROR_MESSAGE])
  })
})
