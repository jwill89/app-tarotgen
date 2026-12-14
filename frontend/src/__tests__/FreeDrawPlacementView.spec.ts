import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { h } from 'vue'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { TooltipProvider } from 'reka-ui'
import { RouterView } from 'vue-router'
import FreeDrawPlacementView from '@/views/FreeDrawPlacementView.vue'
import ConfirmDialog from '@/components/ConfirmDialog.vue'
import { useConfirm } from '@/composables/useConfirm'
import { useDecks } from '@/composables/useDecks'
import { useUserSpreads } from '@/composables/useUserSpreads'
import { useToasts } from '@/composables/useToasts'
import { cardImageUrls } from '@/utils/cardImages'
import { mountWithApp, cleanup, signIn, stubApi, testUser, lazyLoad, problem } from './helpers/app'
import { alerts, answerConfirm, confirmDialog, reloadIsHeldBack } from './helpers/page'
import { soon } from '../../../shared/test/web/wait.js'
import type { Deck, Reading, ReadingInfo, UserSpread } from '@/types'

const rws: Deck = {
  deck_id: 1,
  deck_system_id: 1,
  name: 'Rider-Waite Tarot',
  artist: 'Artist',
  purchase_url: '',
  additional_cards: 0,
  card_aspect_w: 5,
  card_aspect_h: 8.6,
  approved: true,
  usable: true,
  system_short_name: 'RWS',
  system_total_cards: 78,
}

const freeDraw: ReadingInfo = {
  deck_id: 1,
  draw: [
    { card_id: 0, reversed: false, card_name: 'The Fool' },
    { card_id: 9, reversed: true, card_name: 'Wheel of Fortune' },
  ],
}

// Owner drew a third card into a spread they had already placed.
const grownSpread: ReadingInfo = {
  deck_id: 1,
  spread: {
    spread_id: 0,
    name: 'My Layout',
    description: '',
    positions: [
      { order: 1, title: 'Root', x: 30, y: 40, rotation: 0 },
      { order: 2, title: 'Branch', x: 60, y: 40, rotation: 15 },
    ],
  },
  draw: [...freeDraw.draw, { card_id: 17, reversed: false, card_name: 'The Star' }],
}

function reading(info: ReadingInfo, overrides: Partial<Reading> = {}): Reading {
  return {
    reading_id: 'abc123',
    reading_info: info,
    reading_time: '2026-10-28T09:00:00Z',
    reading_name: null,
    reading_notes: null,
    reader: 'Reader',
    is_owner: true,
    is_final: false,
    can_draw_more: true,
    can_arrange: true,
    locked: false,
    visibility: 'link',
    expires_at: null,
    ...overrides,
  }
}

const savedSpread: UserSpread = {
  user_spread_id: 12,
  user_id: 7,
  name: 'Two Card Pull',
  description: '',
  card_count: 2,
  positions: [],
  created_at: '2026-10-28T09:00:00Z',
  updated_at: '2026-10-28T09:00:00Z',
}

function loads(body: Reading, extra: Parameters<typeof stubApi>[0] = {}) {
  return stubApi({
    'GET /decks': { body: [rws] },
    'GET /readings/abc123': { body },
    ...extra,
  })
}

async function openPage() {
  // The canvas toolbar's tooltips need the provider App.vue mounts.
  const { wrapper, router } = await mountWithApp(
    { render: () => h(TooltipProvider, null, () => h(FreeDrawPlacementView)) },
    { path: '/reading/abc123/placement' },
  )
  return { wrapper, router }
}

/** The page as its route, which is what asks before it is left; resolves once it has loaded. */
async function openRoute() {
  const { wrapper, router } = await mountWithApp(
    { render: () => h(TooltipProvider, null, () => [h(RouterView), h(ConfirmDialog)]) },
    { path: '/reading/abc123/placement' },
  )
  await soon(() => wrapper.get('.spread-token'))
  return { wrapper, router }
}

const buttonNamed = (name: string) => {
  const found = [...document.body.querySelectorAll<HTMLButtonElement>('button')].find(
    (b) =>
      b.textContent.trim() === name ||
      b.getAttribute('aria-label') === name ||
      b.getAttribute('title') === name,
  )
  if (!found) {
    throw new Error(`No "${name}" button`)
  }
  return found
}
async function click(name: string): Promise<void> {
  buttonNamed(name).click()
  await flushPromises()
}
/** Each tray token's number and (shortened) card name. */
const tray = (wrapper: VueWrapper) =>
  wrapper.findAll('.spread-token').map((t) =>
    t
      .findAll('span')
      .map((s) => s.text())
      .join(' '),
  )
const toastMessages = () => useToasts().toasts.value.map((t) => [t.type, t.message])
const saveDialog = () =>
  [...document.body.querySelectorAll('[role="dialog"]')].find((d) =>
    d.textContent.includes('Save This Layout as a Spread?'),
  )

async function placeAll(wrapper: VueWrapper): Promise<void> {
  while (tray(wrapper).length > 0) {
    wrapper.get('.spread-token').element.dispatchEvent(new MouseEvent('click'))
    await flushPromises()
  }
}

function sent(api: ReturnType<typeof stubApi>, method: string, url: string): unknown {
  const call = api.mock.calls.find(([u, init]) => u === url && init?.method === method)
  return call ? JSON.parse(String(call[1]?.body)) : undefined
}

async function typeInto(selector: string, text: string): Promise<void> {
  const field = document.body.querySelector<HTMLInputElement | HTMLTextAreaElement>(selector)
  if (!field) {
    throw new Error(`No ${selector}`)
  }
  field.value = text
  field.dispatchEvent(new Event('input'))
  await flushPromises()
}

describe('FreeDrawPlacementView', () => {
  beforeEach(() => {
    useDecks().decks.value = []
    useDecks().deckLookup.value = {}
    useUserSpreads().userSpreads.value = []
    useToasts().toasts.value = []
    useConfirm().settle(false)
    signIn(null)
    vi.spyOn(console, 'warn').mockImplementation(() => {})
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })
  afterEach(cleanup)

  it('puts the drawn cards in the tray, named, to be placed', async () => {
    loads(reading(freeDraw))
    const { wrapper } = await openPage()

    expect(wrapper.get('h1').text()).toBe('Arrange Your Draw')
    expect(tray(wrapper)).toEqual(['1 The Fool', '2 Wheel of'])
  })

  it('shows each placed card face up, reversed ones turned', async () => {
    loads(reading(freeDraw))
    const { wrapper } = await openPage()

    await placeAll(wrapper)

    const images = wrapper.findAll('.fdp-card-img')
    expect(images.map((i) => [i.attributes('src'), i.attributes('alt')])).toEqual([
      [cardImageUrls(1, 0).thumb, 'The Fool'],
      [cardImageUrls(1, 9).thumb, 'Wheel of Fortune'],
    ])
    expect(images[1]!.classes()).toContain('reversed')
  })

  it('keeps cards already placed on a spread where they were, with only new ones in the tray', async () => {
    loads(reading(grownSpread))
    const { wrapper } = await openPage()

    expect(tray(wrapper)).toEqual(['3 The Star'])
    const placed = wrapper.findAll('.spread-card').map((c) => {
      const style = (c.element as HTMLElement).style
      return [style.left, style.top, style.getPropertyValue('--rotation')]
    })
    expect(placed).toEqual([
      ['30%', '40%', '0deg'],
      ['60%', '40%', '15deg'],
    ])
  })

  it('names the card in its position editor', async () => {
    loads(reading(freeDraw))
    const { wrapper } = await openPage()
    await placeAll(wrapper)

    await click('Edit title…')

    const dialog = document.body.querySelector('[role="dialog"]')
    expect(dialog?.textContent).toContain('Position #2 — Wheel of Fortune')
    await typeInto('#freedraw-position-title', 'The Turn')
    await click('Done')
    expect(document.body.querySelector('[role="dialog"]')).toBeNull()
  })

  it('sends the visitor home when there is no such reading', async () => {
    loads(reading(freeDraw), { 'GET /readings/abc123': { status: 404, body: problem('Nope') } })
    const { router } = await openPage()

    expect(toastMessages()).toEqual([['error', "We couldn't find a reading with that code."]])
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('home'), lazyLoad)
  })

  it('stays when the reading cannot be loaded just now, and tries again', async () => {
    let down = true
    loads(reading(freeDraw), {
      'GET /readings/abc123': () =>
        down ? { status: 503, body: problem('Back soon.') } : { body: reading(freeDraw) },
    })
    const { wrapper, router } = await openPage()

    expect(wrapper.text()).toContain("Couldn't load this reading. Back soon.")
    expect(router.currentRoute.value.name).toBe('free-draw-placement')

    down = false
    await click('Try again')

    expect(wrapper.text()).not.toContain("Couldn't load")
    expect(tray(wrapper)).toHaveLength(2)
  })

  it('arranges the cards even when the decks cannot be loaded', async () => {
    loads(reading(freeDraw), { 'GET /decks': { status: 503, body: problem('Down.') } })
    const { wrapper } = await openPage()
    await placeAll(wrapper)

    expect(wrapper.findAll('.fdp-card-img').map((i) => i.attributes('src'))).toEqual([
      cardImageUrls(1, 0).thumb,
      cardImageUrls(1, 9).thumb,
    ])
  })

  it('opens the reading itself when it is password-locked', async () => {
    loads(reading(freeDraw), {
      'GET /readings/abc123': { body: { locked: true, reading_id: 'abc123', reading_name: null } },
    })
    const { router } = await openPage()

    expect(toastMessages()).toEqual([['warning', 'Enter the password to open this reading.']])
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
  })

  it('opens the reading itself for someone who may not arrange it', async () => {
    loads(reading(freeDraw, { is_owner: false, can_arrange: false }))
    const { wrapper, router } = await openPage()

    expect(toastMessages()).toEqual([
      ['warning', "This reading's cards can't be arranged here. Only the reader who drew it can."],
    ])
    expect(tray(wrapper)).toEqual([])
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
  })

  it('sends the owner back to a final reading, which can no longer change', async () => {
    loads(reading(freeDraw, { is_final: true }))
    const { router } = await openPage()

    expect(toastMessages()).toEqual([
      ['warning', 'This reading is final and can no longer be edited.'],
    ])
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
    expect(router.currentRoute.value.params.id).toBe('abc123')
  })

  it('lets the owner skip placing the cards', async () => {
    loads(reading(freeDraw))
    const { router } = await openPage()

    await click('Skip Placement')

    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
  })

  it('says what is missing when a card is still to be placed, and saves nothing', async () => {
    const api = loads(reading(freeDraw))
    await openPage()

    await click('Finalize Placement')

    expect(toastMessages()).toEqual([['warning', 'Please place all cards on the canvas first.']])
    expect(sent(api, 'PUT', '/api/readings/abc123/placement')).toBeUndefined()
  })

  describe('leaving a layout that is not saved', () => {
    it('asks first, and stays with the layout when told to', async () => {
      loads(reading(freeDraw))
      const { wrapper, router } = await openRoute()
      await placeAll(wrapper)

      await click('Skip Placement')
      expect(confirmDialog()?.textContent).toContain("hasn't been saved and will be lost")
      await answerConfirm('cancel')

      expect(router.currentRoute.value.name).toBe('free-draw-placement')
      expect(wrapper.findAll('.fdp-card-img')).toHaveLength(2)
      expect(reloadIsHeldBack()).toBe(true)
    })

    it('asks nothing when no card was moved', async () => {
      loads(reading(freeDraw))
      const { router } = await openRoute()
      expect(reloadIsHeldBack()).toBe(false)

      await click('Skip Placement')

      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
    })

    it('asks nothing once it is saved', async () => {
      loads(reading(grownSpread), { 'PUT /readings/abc123/placement': { body: {} } })
      const { wrapper, router } = await openRoute()
      await placeAll(wrapper)

      await click('Finalize Placement')

      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
      expect(confirmDialog()).toBeNull()
    })
  })

  it('saves where each card sits, then offers to keep the layout as a spread', async () => {
    const api = loads(reading(freeDraw), { 'PUT /readings/abc123/placement': { body: {} } })
    const { wrapper } = await openPage()
    await placeAll(wrapper)

    await click('Finalize Placement')

    expect(sent(api, 'PUT', '/api/readings/abc123/placement')).toEqual({
      positions: [
        { title: '', x: 40, y: 40, rotation: 0 },
        { title: '', x: 45, y: 40, rotation: 0 },
      ],
      spread_name: 'Free Draw Placement',
    })
    expect(toastMessages()).toEqual([['success', 'Placement saved!']])
    expect(saveDialog()).toBeDefined()
  })

  it('goes straight back to a grown spread once saved, under its own name', async () => {
    const api = loads(reading(grownSpread), { 'PUT /readings/abc123/placement': { body: {} } })
    const { wrapper, router } = await openPage()
    await placeAll(wrapper)

    await click('Finalize Placement')

    expect(sent(api, 'PUT', '/api/readings/abc123/placement')).toMatchObject({
      spread_name: 'My Layout',
    })
    expect(saveDialog()).toBeUndefined()
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
  })

  it("shows the server's error when the placement can't be saved", async () => {
    loads(reading(freeDraw), {
      'PUT /readings/abc123/placement': { status: 429, body: problem('Too many requests.') },
    })
    const { wrapper } = await openPage()
    await placeAll(wrapper)

    await click('Finalize Placement')

    expect(toastMessages()).toEqual([['error', 'Too many requests.']])
    expect(saveDialog()).toBeUndefined()
    expect(buttonNamed('Finalize Placement').disabled).toBe(false)
  })

  it('keeps the layout and takes in the new card when more were drawn in another tab', async () => {
    let info = freeDraw
    let changed = true
    const api = loads(reading(freeDraw), {
      'GET /readings/abc123': () => ({ body: reading(info) }),
      'PUT /readings/abc123/placement': () =>
        changed ? { status: 409, body: problem('Reload it.') } : { body: {} },
    })
    const { wrapper } = await openPage()
    await placeAll(wrapper)

    info = { deck_id: 1, draw: grownSpread.draw }
    await click('Finalize Placement')

    expect(toastMessages()).toEqual([
      ['warning', 'This reading was changed somewhere else. Check the cards, then save again.'],
    ])
    expect(wrapper.findAll('.fdp-card-img')).toHaveLength(2)
    expect(tray(wrapper)).toEqual(['3 The Star'])

    changed = false
    await placeAll(wrapper)
    await click('Finalize Placement')

    const puts = api.mock.calls.filter(([, init]) => init?.method === 'PUT')
    expect(JSON.parse(String(puts.at(-1)?.[1]?.body)).positions).toHaveLength(3)
  })

  it('opens the reading when it was made final in another tab meanwhile', async () => {
    let final = false
    loads(reading(freeDraw), {
      'GET /readings/abc123': () => ({
        body: reading(freeDraw, { is_final: final, can_arrange: !final }),
      }),
      'PUT /readings/abc123/placement': { status: 409, body: problem('Final.') },
    })
    const { wrapper, router } = await openRoute()
    await placeAll(wrapper)

    final = true
    await click('Finalize Placement')

    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
    expect(confirmDialog()).toBeNull()
  })

  it('says the session ended, and keeps the layout for another try', async () => {
    signIn(testUser())
    loads(reading(freeDraw), {
      'PUT /readings/abc123/placement': { status: 403, body: problem('Not yours.') },
      'GET /auth/me': { body: { user: null } },
    })
    const { wrapper } = await openPage()
    await placeAll(wrapper)

    await click('Finalize Placement')

    expect(toastMessages()).toEqual([
      [
        'error',
        "You've been signed out, so the layout wasn't saved. Log in again in another tab, then save it here.",
      ],
    ])
    expect(wrapper.findAll('.fdp-card-img')).toHaveLength(2)
  })

  describe('keeping the layout as a spread', () => {
    async function finalized(extra: Parameters<typeof stubApi>[0] = {}) {
      const api = loads(reading(freeDraw), {
        'PUT /readings/abc123/placement': { body: {} },
        ...extra,
      })
      const page = await openPage()
      await placeAll(page.wrapper)
      await click('Finalize Placement')
      useToasts().toasts.value = []
      return { api, ...page }
    }

    it('needs a name, and says so', async () => {
      const { api } = await finalized()

      await typeInto('#freedraw-spread-name', '   ')
      await click('Save Spread')

      expect(alerts()).toEqual(['Enter a name for the spread.'])
      expect(document.activeElement?.id).toBe('freedraw-spread-name')
      expect(sent(api, 'POST', '/api/spreads')).toBeUndefined()
    })

    it("submits a guest's layout for review as a public spread", async () => {
      const { api, router } = await finalized({ 'POST /spreads': { status: 201, body: {} } })

      expect(saveDialog()?.textContent).not.toContain('Save As')
      await typeInto('#freedraw-spread-name', '  Two Card Pull ')
      await typeInto('#freedraw-description', ' Left and right. ')
      await click('Save Spread')

      expect(sent(api, 'POST', '/api/spreads')).toEqual({
        name: 'Two Card Pull',
        description: 'Left and right.',
        card_count: 2,
        positions: [
          { order: 1, title: '', x: 40, y: 40, rotation: 0 },
          { order: 2, title: '', x: 45, y: 40, rotation: 0 },
        ],
      })
      expect(toastMessages()).toEqual([['success', 'Spread submitted for review!']])
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
    })

    it("saves a signed-in user's layout to their own spreads", async () => {
      signIn(testUser())
      const { api } = await finalized({
        'POST /account/spreads': { status: 201, body: savedSpread },
      })

      expect(saveDialog()?.textContent).toContain('Saved to your personal collection.')
      await typeInto('#freedraw-spread-name', 'Two Card Pull')
      await click('Save Spread')

      expect(sent(api, 'POST', '/api/account/spreads')).toMatchObject({ name: 'Two Card Pull' })
      expect(toastMessages()).toEqual([['success', 'Spread saved to your personal collection!']])
    })

    it('lets a signed-in user submit it as a public spread instead', async () => {
      signIn(testUser())
      const { api } = await finalized({ 'POST /spreads': { status: 201, body: {} } })

      await click('Public')
      expect(saveDialog()?.textContent).toContain('Submitted for review to become a public spread.')
      await typeInto('#freedraw-spread-name', 'Two Card Pull')
      await click('Save Spread')

      expect(sent(api, 'POST', '/api/spreads')).toMatchObject({ name: 'Two Card Pull' })
    })

    it('says when the spread could not be saved, and keeps what was typed to try again', async () => {
      let refuse = true
      const { router } = await finalized({
        'POST /spreads': () =>
          refuse ? { status: 429, body: problem('Too many requests.') } : { status: 201, body: {} },
      })

      await typeInto('#freedraw-spread-name', 'Two Card Pull')
      await typeInto('#freedraw-description', 'Left and right.')
      await click('Save Spread')

      expect(alerts()).toEqual(['Too many requests.'])
      expect(router.currentRoute.value.name).toBe('free-draw-placement')
      const typed = [...(saveDialog()?.querySelectorAll('input, textarea') ?? [])]
      expect(typed.map((el) => (el as HTMLInputElement | HTMLTextAreaElement).value)).toEqual([
        'Two Card Pull',
        'Left and right.',
      ])

      refuse = false
      await click('Save Spread')

      expect(toastMessages()).toEqual([['success', 'Spread submitted for review!']])
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
    })

    it("says why a signed-in user's spread could not be saved", async () => {
      signIn(testUser())
      await finalized({
        'POST /account/spreads': {
          status: 422,
          body: problem('You already have a spread with that name.', {
            errors: [
              { location: 'body.name', message: 'You already have a spread with that name.' },
            ],
          }),
        },
      })

      await typeInto('#freedraw-spread-name', 'Two Card Pull')
      await click('Save Spread')

      expect(alerts()).toEqual(['You already have a spread with that name.'])
      expect(document.activeElement?.id).toBe('freedraw-spread-name')
    })

    it('can be skipped, going on to the reading', async () => {
      const { api, router } = await finalized()

      await click('Skip')

      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('reading'), lazyLoad)
      expect(api.mock.calls.map(([url]) => url)).not.toContain('/api/spreads')
    })
  })
})
