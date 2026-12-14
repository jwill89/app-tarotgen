import { useAdminList } from './useAdminList'
import { endpoints } from '@/api/endpoints'
import type { PendingSpread, Spread, SpreadCategory } from '@/types'

/**
 * The lists behind the admin Spreads pages: the public spreads, the library's
 * categories and the submission queue. Each page loads the ones it shows.
 */
export function useAdminSpreads() {
  return {
    spreads: useAdminList<Spread>('the spreads', () => endpoints.admin.spreads.list),
    categories: useAdminList<SpreadCategory>(
      'the spread categories',
      () => endpoints.admin.spreadCategories.list,
    ),
    pending: useAdminList<PendingSpread>(
      'the submissions',
      () => endpoints.admin.pendingSpreads.list,
    ),
  }
}
