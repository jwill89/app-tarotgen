import { describe, it, expect, afterEach, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { RouterView } from 'vue-router'
import SubmitDeckSystemView from '@/views/SubmitDeckSystemView.vue'
import { cleanup, stubApi, signIn, testUser, testRouter, problem } from './helpers/app'
import {
  mountPage,
  resetPageState,
  button,
  hasButton,
  click,
  alerts,
  answerConfirm,
  confirmDialog,
  errorOf,
  reloadIsHeldBack,
  toasts,
  labeled,
  valueOf,
  typeInto,
  enterNumber,
  apiCalls,
  cardHeadings,
  nameCards,
} from './helpers/page'
import { soon } from '../../../shared/test/web/wait.js'
import type { DeckSystemCard } from '@/types'

const blankCard = (card_id: number, name: string): DeckSystemCard => ({
  deck_system_id: 0,
  card_id,
  name,
  keywords: null,
  meaning: null,
  advice: null,
  reversed_keywords: null,
  reversed_meaning: null,
  reversed_advice: null,
})

const submitButton = () => button('Submit Deck System')

describe('SubmitDeckSystemView', () => {
  beforeEach(() => {
    resetPageState()
    signIn(testUser())
  })
  afterEach(cleanup)

  it('asks a signed-out visitor to log in, returning them here after', async () => {
    signIn(null)
    stubApi({})
    await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })

    expect(document.body.textContent).toContain('You must be logged in to submit a deck system.')
    const link = [...document.body.querySelectorAll('a')].find(
      (a) => a.textContent.trim() === 'logged in',
    )
    expect(link?.getAttribute('href')).toBe('/login?redirect=/submit-deck-system')
    expect(hasButton('Submit Deck System')).toBe(false)
  })

  it('starts with 78 untitled cards', async () => {
    stubApi({})
    await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })

    expect(valueOf(labeled('Total Cards'))).toBe('78')
    expect(cardHeadings()).toHaveLength(78)
    expect(cardHeadings()[0]).toBe('1 Untitled Card')
  })

  describe('changing the total', () => {
    const three = ['1 The Fool', '2 The Magician', '3 The High Priestess']

    beforeEach(async () => {
      stubApi({})
      await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })
      await nameCards(['The Fool', 'The Magician', 'The High Priestess'])
    })

    it('cuts or adds cards at the end, and gives back a cut card with what it held', async () => {
      await enterNumber(labeled('Total Cards'), 2)
      expect(cardHeadings()).toEqual(three.slice(0, 2))

      await enterNumber(labeled('Total Cards'), 4)
      expect(cardHeadings()).toEqual([...three, '4 Untitled Card'])
    })

    it('leaves the cards alone when the field is cleared', async () => {
      const total = labeled('Total Cards')
      await enterNumber(total, '')

      expect(cardHeadings()).toEqual(three)
      expect(valueOf(total)).toBe('3')
    })

    it('keeps the cards through a jump to the lowest total (Home) and back', async () => {
      const total = labeled('Total Cards')
      total.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', bubbles: true }))
      await flushPromises()
      expect(cardHeadings()).toEqual(three.slice(0, 1))

      await enterNumber(total, 3)
      expect(cardHeadings()).toEqual(three)
    })
  })

  it('says what is missing when submitted early, and opens the first unnamed card', async () => {
    const api = stubApi({})
    await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })
    await enterNumber(labeled('Total Cards'), 2)
    expect(submitButton().disabled).toBe(false)

    await click(submitButton())

    expect(errorOf(labeled('System Name'))).toBe('Enter a name for the system.')
    expect(errorOf(labeled('Short Name'))).toBe('Enter a short name.')
    expect(document.activeElement).toBe(labeled('System Name'))
    expect(alerts()).toContain('Every card needs a title. 2 of 2 have none yet.')

    await typeInto(labeled('System Name'), 'Marseille')
    await typeInto(labeled('Short Name'), 'TdM')
    await click(submitButton())

    expect(alerts()).toEqual(['Every card needs a title. 2 of 2 have none yet.'])
    await soon(() => expect(document.activeElement).toBe(labeled('Card Title')))
    expect(api).not.toHaveBeenCalled()
  })

  it('sends the trimmed system with every card, then thanks the submitter', async () => {
    const api = stubApi({ 'POST /deck-systems': { status: 201, body: {} } })
    await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })

    await typeInto(labeled('System Name'), ' Marseille ')
    await typeInto(labeled('Short Name'), ' TdM ')
    await nameCards(['Le Mat', 'Le Bateleur'])
    const [keywords] = [...document.body.querySelectorAll('label')]
      .filter((l) => l.textContent.trim() === 'Keywords')
      .map((l) => document.getElementById(l.htmlFor))
    if (!keywords) {
      throw new Error('No Keywords field for the first card')
    }
    await typeInto(keywords, 'beginnings')
    await click(submitButton())

    expect(apiCalls(api)).toEqual([
      [
        'POST',
        '/api/deck-systems',
        {
          name: 'Marseille',
          short_name: 'TdM',
          total_cards: 2,
          cards: [
            { ...blankCard(1, 'Le Mat'), keywords: 'beginnings' },
            blankCard(2, 'Le Bateleur'),
          ],
        },
      ],
    ])
    expect(document.body.textContent).toContain(
      'Thank you! Your deck system submission has been received and will be reviewed by an admin.',
    )
    expect(toasts()).toEqual(['Deck system submitted successfully!'])
    expect(hasButton('Submit Deck System')).toBe(false)
  })

  it("keeps the form and shows the server's reason when the submission is refused", async () => {
    stubApi({
      'POST /deck-systems': { status: 422, body: problem('A system with that name exists.') },
    })
    await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })
    await typeInto(labeled('System Name'), 'Marseille')
    await typeInto(labeled('Short Name'), 'TdM')
    await nameCards(['Le Mat'])

    await click(submitButton())

    // Beside the button just pressed, not at the top of a page 200 cards long.
    expect(alerts()).toEqual(['A system with that name exists.'])
    expect(
      submitButton().compareDocumentPosition(document.querySelector('.deck-system-cards')!) &
        Node.DOCUMENT_POSITION_PRECEDING,
    ).toBeTruthy()
    const [alert] = document.body.querySelectorAll('.settings-panel [role="alert"]')
    expect(
      alert!.compareDocumentPosition(document.querySelector('.deck-system-cards')!) &
        Node.DOCUMENT_POSITION_PRECEDING,
    ).toBeTruthy()
    expect(hasButton('Submit Deck System')).toBe(true)
    expect(toasts()).toEqual([])
  })

  it('puts a refused field beside that field', async () => {
    stubApi({
      'POST /deck-systems': {
        status: 422,
        body: problem('Short name is too long.', {
          errors: [{ message: 'Short name is too long.', location: 'body.short_name' }],
        }),
      },
    })
    await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })
    await typeInto(labeled('System Name'), 'Marseille')
    await typeInto(labeled('Short Name'), 'TdM')
    await nameCards(['Le Mat'])

    await click(submitButton())

    expect(errorOf(labeled('Short Name'))).toBe('Short name is too long.')
    expect(document.activeElement).toBe(labeled('Short Name'))
  })

  it('keeps the form when the session has ended, and says how to send it', async () => {
    stubApi({ 'POST /deck-systems': { status: 401, body: problem('Not authenticated') } })
    await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })
    await typeInto(labeled('System Name'), 'Marseille')
    await typeInto(labeled('Short Name'), 'TdM')
    await nameCards(['Le Mat'])

    await click(submitButton())

    expect(alerts()).toEqual([
      'Your session has ended. Sign in again in another tab, then try again.',
    ])
    expect(cardHeadings()).toEqual(['1 Le Mat'])
  })

  it('sends one submission however often the button is pressed', async () => {
    const api = stubApi({ 'POST /deck-systems': { status: 201, body: {} } })
    await mountPage(SubmitDeckSystemView, { path: '/submit-deck-system' })
    await typeInto(labeled('System Name'), 'Marseille')
    await typeInto(labeled('Short Name'), 'TdM')
    await nameCards(['Le Mat'])

    const submit = submitButton()
    submit.click()
    submit.click()
    await flushPromises()

    expect(api).toHaveBeenCalledOnce()
  })

  describe('leaving', () => {
    const open = async () => {
      const router = testRouter()
      await router.push('/terms')
      await mountPage(RouterView, { router, path: '/submit-deck-system' })
      return router
    }

    it('asks before a half-typed system is lost', async () => {
      stubApi({})
      const router = await open()
      expect(reloadIsHeldBack()).toBe(false)
      await nameCards(['Le Mat'])
      expect(reloadIsHeldBack()).toBe(true)

      const leaving = router.push('/terms')
      await soon(() =>
        expect(confirmDialog()?.textContent).toContain("This deck system hasn't been submitted"),
      )
      await answerConfirm('cancel')
      await leaving

      expect(router.currentRoute.value.path).toBe('/submit-deck-system')
      expect(cardHeadings()).toEqual(['1 Le Mat'])
    })

    it('asks nothing once it is submitted', async () => {
      stubApi({ 'POST /deck-systems': { status: 201, body: {} } })
      const router = await open()
      await typeInto(labeled('System Name'), 'Marseille')
      await typeInto(labeled('Short Name'), 'TdM')
      await nameCards(['Le Mat'])
      await click(submitButton())

      await router.push('/terms')

      expect(confirmDialog()).toBeNull()
      expect(router.currentRoute.value.path).toBe('/terms')
    })
  })
})
