import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { defineComponent } from 'vue'
import { useWebImages } from '@/composables/useWebImages'
import type { Deck } from '@/types'
import { cleanup, signIn, stubApi, testUser } from './helpers/app'
import { apiCalls, mountPage, resetPageState, toasts } from './helpers/page'

const deck = (deck_id: number, name: string): Deck => ({
  deck_id,
  name,
  artist: '',
  purchase_url: '',
  deck_system_id: 1,
  system_short_name: 'RWS',
  system_total_cards: 78,
  additional_cards: 0,
  card_aspect_w: 5,
  card_aspect_h: 8.6,
  approved: true,
  usable: true,
  submitted_by: null,
})

async function mountImages() {
  let held: ReturnType<typeof useWebImages> | undefined
  const Page = defineComponent({
    setup() {
      held = useWebImages()
      return () => null
    },
  })
  await mountPage(Page, { path: '/admin/decks' })
  if (!held) {
    throw new Error('Not mounted')
  }
  return held
}

// The run as an admin sees it is in AdminDecksView's spec.
describe('useWebImages', () => {
  beforeEach(() => {
    resetPageState()
    signIn(testUser({ is_admin: true }))
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })
  afterEach(cleanup)

  it('can be started again after a run that broke', async () => {
    let readable = false
    const api = stubApi({
      'POST /admin/decks/1/images': () =>
        readable ? { body: { generated: 78, skipped: 0, failed: 0 } } : { status: 204 },
    })
    const { progress, generateAll } = await mountImages()

    await expect(generateAll([deck(1, 'Thoth')])).rejects.toThrow(TypeError)
    expect(progress.value).toBeNull()

    readable = true
    await generateAll([deck(1, 'Thoth')])
    expect(apiCalls(api)).toHaveLength(2)
    expect(toasts()).toEqual(['1 of 1 deck(s): 78 card(s) processed, 0 already current.'])
  })
})
