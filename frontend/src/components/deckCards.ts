import type { DeckSystemCard } from '@/types'

/**
 * Shared helpers for the deck-system card editor.
 *
 * Lives in a plain `.ts` rather than alongside the SFC because a type exported
 * from a `.vue` resolves to `any` under the eslint type-checker — the same
 * reason `components/spreadCanvas.ts` exists.
 */

/**
 * Imperative surface of DeckCardListEditor, for callers that hold a template
 * ref (they annotate it with this type).
 */
export interface DeckCardListEditorApi {
  /**
   * Expand + focus the first card missing a name. Returns false when every card
   * is named, so a caller can use it as its own validation gate.
   */
  revealFirstMissing: () => boolean
  expandAll: () => void
  collapseAll: () => void
}

/**
 * A blank row. `deck_system_id` is 0 for not-yet-saved systems — the create
 * endpoint rebuilds every card row and re-derives card_id from the array index
 * (DeckSystemController::create), so the placeholder never reaches the DB.
 */
export function emptyCard(cardId: number): DeckSystemCard {
  return {
    deck_system_id: 0,
    card_id: cardId,
    name: '',
    keywords: null,
    meaning: null,
    advice: null,
    reversed_keywords: null,
    reversed_meaning: null,
    reversed_advice: null,
  }
}

/** The most cards a deck system can have, and the most a deck can add to its system's; the API refuses more. */
export const MAX_CARDS = 200

export function missingNameCount(cards: DeckSystemCard[]): number {
  return cards.filter((c) => c.name.trim() === '').length
}

/** What to tell someone saving a system with cards still unnamed; undefined when every card has its name. */
export function missingNamesMessage(cards: DeckSystemCard[]): string | undefined {
  const missing = missingNameCount(cards)
  if (missing === 0) {
    return undefined
  }
  return `Every card needs a title. ${missing} of ${cards.length} ${missing === 1 ? 'has' : 'have'} none yet.`
}
