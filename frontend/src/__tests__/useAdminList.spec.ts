import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { defineComponent } from 'vue'
import { flushPromises } from '@vue/test-utils'
import {
  adminListFrom,
  failureOf,
  useAdminList,
  type AdminList,
  type AdminListAnswer,
} from '@/composables/useAdminList'
import { useToasts } from '@/composables/useToasts'
import { cleanup, mountWithApp, signIn, stubApi, testUser, problem } from './helpers/app'
import { resetPageState } from './helpers/page'

/** A list of names with a filter, as a page holds it (useAdminApi needs the router). */
async function mountList(): Promise<AdminList<string, boolean>> {
  let held: AdminList<string, boolean> | undefined
  const Page = defineComponent({
    setup() {
      held = useAdminList<string, boolean>('the names', (all) => `/names?all=${String(all)}`, false)
      return () => null
    },
  })
  await mountWithApp(Page, { path: '/admin' })
  if (!held) {
    throw new Error('Not mounted')
  }
  return held
}

/** Answers `/admin/names`, each request when its turn is let go. */
function heldAnswers() {
  const waiting: ((reply: { status?: number; body: unknown }) => void)[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(
      () =>
        new Promise<Response>((resolve) => {
          waiting.push(({ status = 200, body }) => {
            resolve(new Response(JSON.stringify(body), { status }))
          })
        }),
    ),
  )
  return {
    /** Answer the request made `index`th. */
    async answer(index: number, reply: { status?: number; body: unknown }) {
      waiting[index]?.(reply)
      await flushPromises()
    },
  }
}

describe('useAdminList', () => {
  beforeEach(() => {
    resetPageState()
    signIn(testUser({ is_admin: true }))
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })
  afterEach(cleanup)

  it('is neither loaded nor failed until it is asked for', async () => {
    const api = stubApi({})
    const list = await mountList()

    expect(api).not.toHaveBeenCalled()
    expect(list).toMatchObject({ rows: [], loaded: false, loading: false, failure: null })
  })

  it('tells a failed load from an empty list, without a toast, and clears it on success', async () => {
    let up = false
    stubApi({
      'GET /admin/names': () =>
        up ? { body: [] } : { status: 503, body: problem('The database is busy.') },
    })
    const list = await mountList()

    expect(await list.load()).toBe(false)
    expect(list).toMatchObject({ loaded: false, failure: 'The database is busy.' })
    expect(useToasts().toasts.value).toEqual([])

    up = true
    expect(await list.load()).toBe(true)
    expect(list).toMatchObject({ rows: [], loaded: true, loading: false, failure: null })
  })

  it('keeps the rows and their filter when a load fails, and retries what was asked for', async () => {
    let up = true
    const api = stubApi({
      'GET /admin/names': (_body, url) =>
        up
          ? { body: url.searchParams.get('all') === 'true' ? ['Ada', 'Bo'] : ['Ada'] }
          : { status: 503, body: problem('Busy.') },
    })
    const list = await mountList()
    await list.load()

    up = false
    expect(await list.load(true)).toBe(false)
    expect(list).toMatchObject({ rows: ['Ada'], shown: false, loaded: true, failure: 'Busy.' })

    up = true
    expect(await list.load()).toBe(true)
    expect(api).toHaveBeenLastCalledWith('/api/admin/names?all=true', expect.anything())
    expect(list).toMatchObject({ rows: ['Ada', 'Bo'], shown: true, failure: null })
  })

  it('drops the answer to a load that a newer one has overtaken', async () => {
    const server = heldAnswers()
    const list = await mountList()
    const first = list.load(true)
    const second = list.load(false)

    await server.answer(1, { body: ['Ada'] })
    await server.answer(0, { body: ['Ada', 'Bo'] })

    expect(list).toMatchObject({ rows: ['Ada'], shown: false, loading: false })
    expect(await Promise.all([first, second])).toEqual([true, true])
  })

  it('says nothing of an ended session, which is on its way to the login page', async () => {
    stubApi({ 'GET /admin/names': { status: 401, body: problem('Unauthorized') } })
    const list = await mountList()

    expect(await list.load()).toBe(false)
    expect(list).toMatchObject({ loaded: false, failure: null })
  })

  it('can be tried again after an answer that could not be read', async () => {
    const list = await mountList()
    stubApi({ 'GET /admin/names': {} }) // 200, with nothing in it

    expect(await list.load()).toBe(false)
    expect(list.failure).toBe("The server's answer couldn't be read. Please try again.")
    expect(list.loading).toBe(false)
  })

  it('can be tried again after a read that broke', async () => {
    const read = vi
      .fn<() => Promise<AdminListAnswer<string>>>()
      .mockRejectedValueOnce(new Error('Broken'))
      .mockResolvedValue({ rows: ['Ann'], failure: null })
    const list = adminListFrom('the names', read, undefined)

    await expect(list.load()).rejects.toThrow('Broken')
    expect(list.loading).toBe(false)

    expect(await list.load()).toBe(true)
    expect(list.rows).toEqual(['Ann'])
  })
})

describe('failureOf', () => {
  it('names every list that failed in one sentence, with the first reason', () => {
    const decks = { name: 'the decks', failure: null }
    const systems = { name: 'the deck systems', failure: 'Busy.' }
    const submissions = { name: 'the submitted decks', failure: 'Down.' }

    expect(failureOf([decks])).toBeNull()
    expect(failureOf([decks, systems])).toBe("Couldn't load the deck systems. Busy.")
    expect(failureOf([decks, systems, submissions])).toBe(
      "Couldn't load the deck systems and the submitted decks. Busy.",
    )
  })
})
