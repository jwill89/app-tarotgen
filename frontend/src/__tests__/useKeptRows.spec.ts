import { describe, it, expect } from 'vitest'
import { useKeptRows } from '@/composables/useKeptRows'

const start = () => {
  const { resize, forget } = useKeptRows((index) => ({ name: `blank ${index + 1}` }))
  const rows = [{ name: 'a' }, { name: 'b' }, { name: 'c' }]
  return { rows, resize, forget, names: () => rows.map((row) => row.name) }
}

describe('useKeptRows', () => {
  it('cuts from the end and fills in blank rows past it', () => {
    const { rows, resize, names } = start()

    resize(rows, 5)
    expect(names()).toEqual(['a', 'b', 'c', 'blank 4', 'blank 5'])

    resize(rows, 1)
    expect(names()).toEqual(['a'])
  })

  it('gives back what it cut, however the total got back up', () => {
    const { rows, resize, names } = start()

    resize(rows, 2)
    resize(rows, 1)
    resize(rows, 2)
    expect(names()).toEqual(['a', 'b'])
    resize(rows, 4)
    expect(names()).toEqual(['a', 'b', 'c', 'blank 4'])
  })

  it('keeps the rows that stay as the same objects', () => {
    const { rows, resize } = start()
    const [first] = rows

    resize(rows, 2)
    resize(rows, 6)

    expect(rows[0]).toBe(first)
  })

  it.each([undefined, Number.NaN, 0, -3])('leaves the list alone for %s', (total) => {
    const { rows, resize, names } = start()

    resize(rows, total)

    expect(names()).toEqual(['a', 'b', 'c'])
  })

  it('forgets the rows of a list that was replaced', () => {
    const { rows, resize, forget, names } = start()
    resize(rows, 1)

    forget()
    resize(rows, 2)

    expect(names()).toEqual(['a', 'blank 2'])
  })

  it('never brings a row back twice after something else restored it', () => {
    const { rows, resize, names } = start()
    resize(rows, 1)
    rows.push({ name: 'b' }, { name: 'c' }) // an undo

    resize(rows, 5)

    expect(names()).toEqual(['a', 'b', 'c', 'blank 4', 'blank 5'])
  })
})
