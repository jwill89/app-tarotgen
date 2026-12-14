/**
 * A list of form rows whose length follows a number field (a deck's cards, a
 * spread's positions). Lowering the number cuts rows off the end but keeps what
 * was in them, so a total that was mistyped, or passed through on the way to
 * another, costs nothing once it is put right.
 *
 * Rows are kept by their place in the list: what comes back as row 12 is what
 * was last cut from row 12, whatever an undo did to the list in between.
 *
 * @param blank - Makes the row at `index` when nothing was kept for it.
 */
export function useKeptRows<T>(blank: (index: number) => T) {
  const kept = new Map<number, T>()

  /**
   * Cut or grow `rows`, in place, to `total` rows. The rows that stay are the
   * same objects, so a field being typed in isn't mounted again. Anything that
   * isn't at least one row (a field still blank) leaves the list as it is.
   */
  function resize(rows: T[], total: number | undefined): void {
    if (total === undefined || !(total >= 1)) {
      return
    }
    const target = Math.floor(total)
    for (const [i, row] of rows.splice(target).entries()) {
      kept.set(target + i, row)
    }
    while (rows.length < target) {
      const index = rows.length
      rows.push(kept.get(index) ?? blank(index))
      kept.delete(index)
    }
  }

  /** Drop what was kept, for a list that now holds something else. */
  function forget(): void {
    kept.clear()
  }

  return { resize, forget }
}
