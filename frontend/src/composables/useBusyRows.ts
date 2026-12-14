import { ref } from 'vue'

/**
 * Which rows of a table have an action under way. Each row waits only for its
 * own: it stays busy until the action settles, and a second press in the
 * meantime does nothing.
 */
export function useBusyRows<Id extends string | number>() {
  const busy = ref(new Set<string | number>())

  function isBusy(id: Id): boolean {
    return busy.value.has(id)
  }

  /** Run a row's action, unless that row already has one under way. */
  async function run(id: Id, action: () => Promise<unknown>): Promise<void> {
    if (isBusy(id)) {
      return
    }
    busy.value.add(id)
    try {
      await action()
    } finally {
      busy.value.delete(id)
    }
  }

  return { isBusy, run }
}
