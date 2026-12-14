import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { h, ref } from 'vue'
import { flushPromises } from '@vue/test-utils'
import { TooltipProvider } from 'reka-ui'
import SpreadEditor from '@/components/admin/SpreadEditor.vue'
import { mountWithApp, cleanup } from './helpers/app'
import {
  alerts,
  button as bodyButton,
  choose,
  enterNumber,
  errorOf,
  labeled,
  typeInto,
  valueOf,
} from './helpers/page'
import { problemBody } from './helpers/api'
import type { ApiResult } from '@/composables/useApi'
import type { Spread, SpreadCategory, SpreadPosition } from '@/types'

/** What the editor sends on save, as far as these tests read it. */
interface Saved {
  name: string
  positions: SpreadPosition[]
  category_id?: number
}

const threeCard: Spread = {
  spread_id: 3,
  name: 'Past, Present, Future',
  description: 'A **classic** three-card line.',
  card_count: 3,
  category_id: 2,
  category_name: 'Love & relationships',
  category_sort_order: 2,
  // Out of order on purpose: the editor lays them out by `order`.
  positions: [
    { order: 3, title: 'Future', x: 70, y: 50, rotation: 0 },
    { order: 1, title: 'Past', x: 30, y: 50, rotation: 0, description: 'What led here' },
    { order: 2, title: 'Present', x: 50, y: 50, rotation: 90 },
  ],
}

const categories: SpreadCategory[] = [
  { category_id: 1, name: 'General', sort_order: 1, spread_count: 4 },
  { category_id: 2, name: 'Love & relationships', sort_order: 2, spread_count: 1 },
]

async function mountEditor(
  initial: Spread | null,
  saveLabel?: string,
  categoryList?: SpreadCategory[],
) {
  const spread = ref(initial)
  // The page's answer, which never comes unless a test gives one.
  const save = vi.fn<(saved: Saved) => Promise<ApiResult<unknown>>>(() => new Promise(() => {}))
  // The canvas toolbar's tooltips need the provider App.vue mounts.
  const { wrapper } = await mountWithApp(TooltipProvider, {
    slots: {
      default: () =>
        h(SpreadEditor, { spread: spread.value, save, saveLabel, categories: categoryList }),
    },
  })
  const editor = wrapper.getComponent(SpreadEditor)
  const field = (label: string) => {
    const caption = wrapper.findAll('label').find((l) => l.text().startsWith(label))
    const id = caption?.attributes('for') ?? ''
    return wrapper.get<HTMLInputElement>(`#${CSS.escape(id)}`)
  }
  const button = (name: string) => {
    const found = wrapper
      .findAll('button')
      .find(
        (b) =>
          b.text() === name ||
          b.attributes('aria-label') === name ||
          b.attributes('title') === name,
      )
    if (!found) {
      throw new Error(`No "${name}" button`)
    }
    return found
  }
  const click = async (name: string) => {
    await button(name).trigger('click')
    await flushPromises()
  }
  return { wrapper, editor, save, spread, field, button, click }
}

describe('SpreadEditor', () => {
  beforeEach(() => {
    // Mounted outside a routed page, so its leave guard has no route to watch,
    // which vue-router warns about. The pages' specs cover leaving.
    vi.spyOn(console, 'warn').mockImplementation(() => {})
  })
  afterEach(cleanup)

  it('starts a new spread with one card waiting to be placed', async () => {
    const { wrapper, field } = await mountEditor(null)

    expect(field('Spread Name').element.value).toBe('')
    expect(field('Number of Cards').element.value).toBe('1')
    expect(wrapper.findAll('.spread-token').map((t) => t.text())).toEqual(['1'])
  })

  it("loads an existing spread's name, description and positions in order", async () => {
    const { wrapper, field } = await mountEditor(threeCard)

    expect(field('Spread Name').element.value).toBe('Past, Present, Future')
    expect(wrapper.get('textarea').element.value).toBe('A **classic** three-card line.')
    expect(field('Number of Cards').element.value).toBe('3')
    expect(wrapper.findAll('.editor-card-title').map((t) => t.text())).toEqual([
      'Past',
      'Present',
      'Future',
    ])
  })

  it('names the description box by its caption alone, not the preview button', async () => {
    const { wrapper } = await mountEditor(null)

    const box = wrapper.get('textarea')
    const captionId = box.attributes('aria-labelledby') ?? ''
    expect(document.getElementById(captionId)?.textContent).toBe('Description (Markdown)')
  })

  // Sanitizing is renderMarkdown's (markdown.spec.ts).
  it('previews the description as rendered markdown', async () => {
    const { wrapper, click } = await mountEditor(threeCard)

    await click('Preview')

    expect(wrapper.get('.content.box strong').text()).toBe('classic')
    expect(wrapper.find('textarea').exists()).toBe(false)

    await click('Edit')
    expect(wrapper.find('textarea').exists()).toBe(true)
  })

  describe('changing the number of cards', () => {
    const titles = (wrapper: Awaited<ReturnType<typeof mountEditor>>['wrapper']) =>
      wrapper.findAll('.editor-card-title').map((t) => t.text())

    it('adds and drops cards, within 1 to 78', async () => {
      const { wrapper } = await mountEditor(null)
      const tray = () => wrapper.findAll('.spread-token').length

      for (const [entered, cards] of [
        [4, 4],
        [2, 2],
        [200, 78],
        [0, 1],
      ] as const) {
        await enterNumber(labeled('Number of Cards'), entered)
        expect(tray()).toBe(cards)
        expect(valueOf(labeled('Number of Cards'))).toBe(String(cards))
      }
    })

    it('waits for the whole number, so typing 12 never passes through 1', async () => {
      const { wrapper } = await mountEditor(threeCard)
      const count = labeled('Number of Cards')

      await typeInto(count, '1')
      expect(titles(wrapper)).toEqual(['Past', 'Present', 'Future'])
      await enterNumber(count, 12)

      expect(titles(wrapper)).toEqual(['Past', 'Present', 'Future'])
      expect(wrapper.findAll('.spread-token')).toHaveLength(9)
    })

    it('keeps the cards when the field is cleared', async () => {
      const { wrapper } = await mountEditor(threeCard)
      const count = labeled('Number of Cards')

      await enterNumber(count, '')

      expect(titles(wrapper)).toEqual(['Past', 'Present', 'Future'])
      expect(valueOf(count)).toBe('3')
    })

    it('gives a dropped card back, where it was, when the number goes up again', async () => {
      const { save, click } = await mountEditor(threeCard)

      await enterNumber(labeled('Number of Cards'), 1)
      await enterNumber(labeled('Number of Cards'), 3)
      await click('Save Spread')

      expect(save.mock.calls[0]?.[0].positions).toEqual(
        [...threeCard.positions].sort((a, b) => a.order - b.order),
      )
    })

    it('does not carry a dropped card over to another spread', async () => {
      const { wrapper, spread } = await mountEditor(threeCard)
      await enterNumber(labeled('Number of Cards'), 1)

      spread.value = { ...threeCard, spread_id: 4, name: 'Single', positions: [] }
      await flushPromises()
      await enterNumber(labeled('Number of Cards'), 3)

      expect(wrapper.findAll('.spread-token')).toHaveLength(3)
    })
  })

  it('will not save without a name, and goes to the field', async () => {
    const { save, click } = await mountEditor({ ...threeCard, name: '' })

    await click('Save Spread')

    expect(errorOf(labeled('Spread Name'))).toBe('Enter a name for the spread.')
    expect(document.activeElement).toBe(labeled('Spread Name'))
    expect(save).not.toHaveBeenCalled()
  })

  it('will not save until every card is on the layout', async () => {
    const { save, click } = await mountEditor(threeCard)

    await enterNumber(labeled('Number of Cards'), 4)
    await click('Save Spread')

    expect(alerts()).toEqual(['Every card must be placed on the layout before saving.'])
    expect(save).not.toHaveBeenCalled()
  })

  it('saves the trimmed name, the description and every position in card order', async () => {
    const { save, field, button, click } = await mountEditor(threeCard)

    await field('Spread Name').setValue('  Three Card Line  ')
    await click('Save Spread')

    expect(alerts()).toEqual([])
    expect(save.mock.calls).toEqual([
      [
        {
          name: 'Three Card Line',
          description: 'A **classic** three-card line.',
          card_count: 3,
          positions: [
            { order: 1, title: 'Past', x: 30, y: 50, rotation: 0, description: 'What led here' },
            { order: 2, title: 'Present', x: 50, y: 50, rotation: 90 },
            { order: 3, title: 'Future', x: 70, y: 50, rotation: 0 },
          ],
        },
      ],
    ])
    expect(button('Save Spread').classes()).toContain('is-loading')
  })

  it('saves once however often the button is pressed, until the page says how it went', async () => {
    const { editor, save, button, click } = await mountEditor(threeCard)
    let answer: (result: ApiResult<unknown>) => void = () => {}
    save.mockImplementation(() => new Promise((resolve) => (answer = resolve)))

    const press = button('Save Spread').element as HTMLButtonElement
    press.click()
    press.click()
    await flushPromises()
    expect(save).toHaveBeenCalledTimes(1)
    expect(press.disabled).toBe(true)

    answer({
      ok: false,
      status: 409,
      data: problemBody(409, 'A spread with that name already exists.'),
      error: 'A spread with that name already exists.',
      networkError: false,
    })
    await flushPromises()
    expect(alerts()).toEqual(['A spread with that name already exists.'])
    expect(press.disabled).toBe(false)
    expect(editor.emitted('saved')).toBeUndefined()

    await click('Save Spread')
    expect(save).toHaveBeenCalledTimes(2)
    expect(alerts()).toEqual([])
    answer({ ok: true, status: 200, data: {} })
    await flushPromises()
    expect(press.disabled).toBe(false)
    expect(editor.emitted('saved')).toHaveLength(1)
  })

  it('can still be saved and canceled after a save that broke', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {})
    const { editor, save, field, button, click } = await mountEditor(threeCard)
    save.mockRejectedValueOnce(new Error('Unreadable answer'))
    editor.vm.$.appContext.config.errorHandler = () => {}

    await click('Save Spread')

    expect(button('Save Spread').attributes('disabled')).toBeUndefined()
    expect(field('Spread Name').element.value).toBe('Past, Present, Future')
    expect(editor.emitted('saved')).toBeUndefined()
    await click('Cancel')
    expect(editor.emitted('cancel')).toHaveLength(1)
  })

  it('takes a custom save label', async () => {
    const { button } = await mountEditor(null, 'Submit for Review')

    expect(button('Submit for Review').exists()).toBe(true)
  })

  it('asks to cancel', async () => {
    const { editor, click } = await mountEditor(threeCard)

    await click('Cancel')

    expect(editor.emitted('cancel')).toHaveLength(1)
  })

  it('titles a position from its edit dialog', async () => {
    const { wrapper, click } = await mountEditor(null)
    await click('Place card 1')

    await click('Edit position…')
    const dialog = document.body.querySelector<HTMLElement>('[role="dialog"]')
    expect(dialog?.textContent).toContain('Position #1')
    const input = dialog?.querySelector<HTMLInputElement>('input')
    if (!input) {
      throw new Error('No position title input')
    }
    input.value = 'The Heart of It'
    input.dispatchEvent(new Event('input'))
    input.dispatchEvent(new KeyboardEvent('keyup', { key: 'Enter' }))
    await flushPromises()

    expect(document.body.querySelector('[role="dialog"]')).toBeNull()
    expect(wrapper.get('.editor-card-title').text()).toBe('The Heart of It')
  })

  it('describes what a position asks from its edit dialog, trimmed, and saves it', async () => {
    const { save, field, click } = await mountEditor(null)
    await click('Place card 1')
    await click('Edit position…')

    const about = labeled('What it asks (optional)')
    expect(about.getAttribute('maxlength')).toBe('280')
    expect(
      document.getElementById(about.getAttribute('aria-describedby') ?? '')?.textContent,
    ).toContain('not what a card here would mean. 280 characters left.')
    await typeInto(about, '  What stands in your way  ')
    expect(document.body.textContent).toContain('253 characters left.')
    bodyButton('Done').click()
    await flushPromises()
    await field('Spread Name').setValue('Obstacle')
    await click('Save Spread')

    expect(save.mock.calls[0]?.[0].positions).toEqual([
      { order: 1, title: '', x: 40, y: 40, rotation: 0, description: 'What stands in your way' },
    ])
  })

  it("shows a loaded position's description in its dialog, and drops one cleared", async () => {
    const { save, click } = await mountEditor(threeCard)
    // Select the first card (Past) on the canvas, then edit it.
    const past = [...document.body.querySelectorAll<HTMLElement>('.spread-card--editor')][0]!
    past.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, button: 0 }))
    past.dispatchEvent(new PointerEvent('pointerup', { bubbles: true }))
    await flushPromises()
    await click('Edit position…')

    const about = labeled('What it asks (optional)')
    expect(valueOf(about)).toBe('What led here')
    await typeInto(about, '   ')
    bodyButton('Done').click()
    await flushPromises()
    await click('Save Spread')

    const saved = save.mock.calls[0]?.[0]
    expect(saved?.positions[0]).toEqual({ order: 1, title: 'Past', x: 30, y: 50, rotation: 0 })
    // Without categories there is no picker, and no category is sent.
    expect(saved && 'category_id' in saved).toBe(false)
  })

  it('picks the library category when given the categories (admin)', async () => {
    const { save, click } = await mountEditor(threeCard, undefined, categories)

    const picker = labeled('Category')
    expect(picker.textContent.trim()).toBe('Love & relationships')
    await choose(picker, 'General')
    await click('Save Spread')

    expect(save.mock.calls[0]?.[0]).toMatchObject({ category_id: 1 })
  })

  it('starts a new spread in the first category', async () => {
    const { save, field, click } = await mountEditor(null, undefined, categories)
    await field('Spread Name').setValue('Fork')
    await click('Place card 1')

    expect(labeled('Category').textContent.trim()).toBe('General')
    await click('Save Spread')
    expect(save.mock.calls[0]?.[0]).toMatchObject({ name: 'Fork', category_id: 1 })
  })

  // The admin page loads its categories beside the form.
  it('starts a new spread in the first category when the categories arrive after it', async () => {
    const list = ref<SpreadCategory[]>([])
    await mountWithApp(TooltipProvider, {
      slots: {
        default: () => h(SpreadEditor, { spread: null, save: vi.fn(), categories: list.value }),
      },
    })
    expect(labeled('Category').textContent.trim()).toBe('Choose a category')

    list.value = categories
    await flushPromises()

    expect(labeled('Category').textContent.trim()).toBe('General')
  })

  it('keeps the card count in step when an undo brings cards back', async () => {
    const { click } = await mountEditor(threeCard)

    await enterNumber(labeled('Number of Cards'), 2)
    await click('Undo')

    expect(valueOf(labeled('Number of Cards'))).toBe('3')
  })

  it('reloads when given another spread', async () => {
    const { spread, field } = await mountEditor(threeCard)

    spread.value = { ...threeCard, spread_id: 4, name: 'Single Card', card_count: 1, positions: [] }
    await flushPromises()

    expect(field('Spread Name').element.value).toBe('Single Card')
    expect(field('Number of Cards').element.value).toBe('1')
  })
})
