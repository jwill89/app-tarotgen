import { shallowReactive } from 'vue'
import { useAdminApi } from './useApi'

/** A list an admin page reads from the API, and how reading it went. */
export interface AdminList<T = unknown, Filter = undefined> {
  /** What the page calls it, as in "Couldn't load the decks." */
  readonly name: string
  /** The rows last loaded. A load that fails keeps them. */
  rows: T[]
  /** The filter `rows` answers to, so a toggle's label never runs ahead of its list. */
  shown: Filter
  /** Whether it has loaded at all: until it has, no rows doesn't mean there are none. */
  loaded: boolean
  /** Whether a load is under way. */
  loading: boolean
  /** Why the last load failed, until one succeeds. */
  failure: string | null
  /**
   * Load it, with `filter` or the one last asked for, and say whether the rows
   * asked for are on the page. A load overtaken by a newer one is dropped, and
   * answers with the newer one's.
   */
  load: (filter?: Filter) => Promise<boolean>
}

/** What a read came back with: the rows to show (null keeps the ones there), and why it failed if it did. */
export interface AdminListAnswer<T> {
  rows: T[] | null
  failure: string | null
}

/**
 * A list read by `read`, which is given the filter asked for. A list that comes
 * from one address is {@link useAdminList}.
 */
export function adminListFrom<T, Filter>(
  name: string,
  read: (filter: Filter) => Promise<AdminListAnswer<T>>,
  initial: Filter,
): AdminList<T, Filter> {
  let asked = initial
  let newest: Promise<boolean> = Promise.resolve(false)

  const list = shallowReactive<AdminList<T, Filter>>({
    name,
    rows: [],
    shown: initial,
    loaded: false,
    loading: false,
    failure: null,
    load(filter = asked) {
      asked = filter
      const mine: Promise<boolean> = show(filter, () => mine === newest)
      newest = mine
      return mine
    },
  })

  async function show(filter: Filter, isNewest: () => boolean): Promise<boolean> {
    list.loading = true
    let answer: AdminListAnswer<T>
    try {
      answer = await read(filter)
    } finally {
      // Even when `read` throws: a failed list can't be tried again while this is set.
      if (isNewest()) {
        list.loading = false
      }
    }
    if (!isNewest()) {
      return newest
    }
    const { rows, failure } = answer
    list.failure = failure
    if (rows === null) {
      return false
    }
    list.rows = rows
    list.shown = filter
    list.loaded = true
    return failure === null
  }

  return list
}

/**
 * One list of an admin page, which AdminListPage shows as loading, failed (with
 * a button that tries again) or loaded.
 *
 * @param name - What the page calls it: "the decks".
 * @param path - Its address, given the filter it is asked for with.
 * @param initial - The filter it starts with.
 */
export function useAdminList<T>(name: string, path: () => string): AdminList<T>
export function useAdminList<T, Filter>(
  name: string,
  path: (filter: Filter) => string,
  initial: Filter,
): AdminList<T, Filter>
export function useAdminList<T, Filter>(
  name: string,
  path: (filter: Filter) => string,
  initial?: Filter,
): AdminList<T, Filter> {
  const api = useAdminApi()

  return adminListFrom<T, Filter>(
    name,
    async (filter) => {
      const result = await api.getResult<T[]>(path(filter))
      if (result.ok) {
        return { rows: result.data, failure: null }
      }
      // A 401 is on its way to the login page, which says why.
      return { rows: null, failure: result.status === 401 ? null : result.error }
    },
    // Left out only by the first signature, whose Filter is undefined.
    initial as Filter,
  )
}

/** What to say when some of a page's lists couldn't be loaded, or null when all were. */
export function failureOf(lists: Pick<AdminList, 'name' | 'failure'>[]): string | null {
  const failed = lists.filter((list) => list.failure !== null)
  const [first] = failed
  if (first === undefined) {
    return null
  }
  const names = new Intl.ListFormat('en').format(failed.map((list) => list.name))
  return `Couldn't load ${names}. ${first.failure}`
}
