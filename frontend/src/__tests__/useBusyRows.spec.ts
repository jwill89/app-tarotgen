import { describe, it, expect, vi } from 'vitest'
import { useBusyRows } from '@/composables/useBusyRows'

describe('useBusyRows', () => {
  it('keeps each row busy for as long as its own action runs', async () => {
    const { isBusy, run } = useBusyRows<number>()
    const finish: (() => void)[] = []
    const wait = () => new Promise<void>((resolve) => finish.push(resolve))

    const runs = [run(1, wait), run(2, wait)]
    expect([isBusy(1), isBusy(2), isBusy(3)]).toEqual([true, true, false])

    finish[0]?.()
    await runs[0]
    expect([isBusy(1), isBusy(2)]).toEqual([false, true])

    finish[1]?.()
    await runs[1]
    expect(isBusy(2)).toBe(false)
  })

  it('ignores a second press on a busy row', async () => {
    const { run } = useBusyRows<number>()
    const action = vi.fn(() => Promise.resolve())

    await Promise.all([run(1, action), run(1, action)])
    expect(action).toHaveBeenCalledTimes(1)

    await run(1, action)
    expect(action).toHaveBeenCalledTimes(2)
  })

  it('lets go of the row when its action throws', async () => {
    const { isBusy, run } = useBusyRows<number>()

    await expect(run(1, () => Promise.reject(new Error('No')))).rejects.toThrow('No')

    expect(isBusy(1)).toBe(false)
  })
})
