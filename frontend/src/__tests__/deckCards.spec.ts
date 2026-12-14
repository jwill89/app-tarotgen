import { describe, it, expect } from 'vitest'
import { emptyCard, missingNameCount, missingNamesMessage } from '@/components/deckCards'

describe('emptyCard', () => {
  it('numbers the card and leaves every optional field null', () => {
    expect(emptyCard(7)).toEqual({
      deck_system_id: 0,
      card_id: 7,
      name: '',
      keywords: null,
      meaning: null,
      advice: null,
      reversed_keywords: null,
      reversed_meaning: null,
      reversed_advice: null,
    })
  })
})

describe('missingNameCount / missingNamesMessage', () => {
  const cards = (...names: string[]) => names.map((name, i) => ({ ...emptyCard(i + 1), name }))

  it('counts blank and whitespace-only names as missing', () => {
    expect(missingNameCount(cards('The Fool', '   ', ''))).toBe(2)
    expect(missingNamesMessage(cards('The Fool', '   ', ''))).toBe(
      'Every card needs a title. 2 of 3 have none yet.',
    )
    expect(missingNamesMessage(cards('The Fool', ''))).toBe(
      'Every card needs a title. 1 of 2 has none yet.',
    )
  })

  it('has nothing to say once every card is named', () => {
    expect(missingNameCount(cards('The Fool', 'The Magician'))).toBe(0)
    expect(missingNamesMessage(cards('The Fool', 'The Magician'))).toBeUndefined()
  })
})
