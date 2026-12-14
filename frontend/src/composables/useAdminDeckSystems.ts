import { useAdminList } from './useAdminList'
import { endpoints } from '@/api/endpoints'
import type { DeckSystem } from '@/types'

/**
 * The lists behind the admin Deck Systems pages: the approved systems and the
 * submissions waiting for review. Each page loads the ones it shows.
 */
export function useAdminDeckSystems() {
  return {
    systems: useAdminList<DeckSystem>('the deck systems', () => endpoints.admin.deckSystems.list),
    pending: useAdminList<DeckSystem>('the submissions', () => endpoints.admin.deckSystems.pending),
  }
}
