import { describe, it, expect, beforeEach, vi } from 'vitest'
import { reloadInto } from '@/utils/pageReload'
import { problem, stubApi } from './helpers/app'

const assign = vi.fn()
const reachable = { 'GET /config': { body: { turnstile_sitekey: null } } }

describe('reloadInto', () => {
  beforeEach(() => {
    sessionStorage.clear()
    assign.mockReset()
    vi.stubGlobal('location', { assign })
  })

  it('loads the app afresh at the page', async () => {
    stubApi(reachable)

    expect(await reloadInto('/daily?month=2')).toBe(true)

    expect(assign).toHaveBeenCalledExactlyOnceWith('/daily?month=2')
  })

  it('reloads a page that fails again only once, whatever another page did', async () => {
    stubApi(reachable)
    await reloadInto('/daily')

    expect(await reloadInto('/daily')).toBe(false)
    expect(await reloadInto('/spreads')).toBe(true)

    expect(assign.mock.calls).toEqual([['/daily'], ['/spreads']])
  })

  it('may reload the same page again later, for the next deploy', async () => {
    stubApi(reachable)
    const now = vi.spyOn(Date, 'now').mockReturnValue(1_000_000)
    await reloadInto('/daily')

    now.mockReturnValue(1_031_000)

    expect(await reloadInto('/daily')).toBe(true)
  })

  it("keeps the page that works while the server can't be reached", async () => {
    stubApi({ 'GET /config': { status: 503, body: problem('Down.') } })

    expect(await reloadInto('/daily')).toBe(false)

    expect(assign).not.toHaveBeenCalled()
  })

  it("never reloads where it couldn't remember having done so", async () => {
    stubApi(reachable)
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new DOMException('full', 'QuotaExceededError')
    })

    expect(await reloadInto('/daily')).toBe(false)

    expect(assign).not.toHaveBeenCalled()
  })
})
