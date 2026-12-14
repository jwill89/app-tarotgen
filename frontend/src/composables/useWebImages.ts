import { ref } from 'vue'
import { useAdminApi } from './useApi'
import { useToasts } from './useToasts'
import { endpoints } from '@/api/endpoints'
import type { Deck } from '@/types'

/** What became of a deck's cards, each with a display image and a thumbnail. */
interface ImageCounts {
  generated: number
  skipped: number
  failed: number
}

/**
 * How far the run over every deck has got, or null when none is going. Shared,
 * so the run carries on when the admin opens another page, and Manage Decks
 * shows it again on the way back.
 */
const progress = ref<{ done: number; total: number } | null>(null)

/** Make decks' web images from their scans, and toast how it went. */
export function useWebImages() {
  const api = useAdminApi()
  const toasts = useToasts()

  function report(scope: string, counts: ImageCounts, unfinished: string[] = []): void {
    const failed =
      counts.failed > 0 ? `, ${counts.failed} failed (unreadable scan or unwritable folder)` : ''
    const summary = [
      `${scope}: ${counts.generated} card(s) processed, ${counts.skipped} already current${failed}.`,
      ...unfinished,
    ].join(' ')
    if (failed || unfinished.length > 0) {
      toasts.warning(summary)
    } else {
      toasts.success(summary)
    }
  }

  async function generate(deck: Deck): Promise<void> {
    const counts = await api.post<ImageCounts>(endpoints.admin.decks.images(deck.deck_id), {})
    if (counts) {
      report(`"${deck.name}"`, counts)
    }
  }

  /**
   * Every deck, one request each: a single request for all of them can outlast
   * the proxy's time limit, and then reads as failed while the server works on.
   * A deck that fails doesn't stop the rest.
   */
  async function generateAll(decks: Deck[]): Promise<void> {
    if (progress.value !== null) {
      return
    }
    const totals: ImageCounts = { generated: 0, skipped: 0, failed: 0 }
    const unfinished: string[] = []
    let done = 0
    try {
      for (const deck of decks) {
        progress.value = { done, total: decks.length }
        const result = await api.sendResult<ImageCounts>(
          'POST',
          endpoints.admin.decks.images(deck.deck_id),
          {},
        )
        if (result.ok) {
          totals.generated += result.data.generated
          totals.skipped += result.data.skipped
          totals.failed += result.data.failed
          done++
        } else {
          unfinished.push(`"${deck.name}" wasn't finished: ${result.error}`)
          if (result.status === 401) {
            // Every deck after this one would be refused too.
            break
          }
        }
      }
    } finally {
      // Even when an answer can't be read: while this is set no run can start.
      progress.value = null
    }
    report(`${done} of ${decks.length} deck(s)`, totals, unfinished)
  }

  return { progress, generate, generateAll }
}
