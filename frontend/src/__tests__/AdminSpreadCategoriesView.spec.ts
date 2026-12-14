import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import SpreadCategoriesView from '@/views/admin/SpreadCategoriesView.vue'
import { useUser } from '@/composables/useUser'
import { cleanup, holdAnswer, stubApi, signIn, testUser, lazyLoad, problem } from './helpers/app'
import {
  mountPage,
  resetPageState,
  button,
  click,
  answerConfirm,
  toasts,
  labeled,
  link,
  pageTitle,
  typeInto,
  apiCalls,
} from './helpers/page'
import { soon } from '../../../shared/test/web/wait.js'
import { categories } from './helpers/spreads'

/** Each category row as its name and spread count. */
const rows = () =>
  [...document.body.querySelectorAll('.category-row')].map((li) => [
    li.querySelector('.category-row__name')?.textContent,
    li.querySelector('.category-row__count')?.textContent,
  ])

describe('admin SpreadCategoriesView', () => {
  beforeEach(() => {
    resetPageState()
    signIn(testUser({ is_admin: true }))
    // A failed call is mirrored to the console by useToasts; keep the run quiet.
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })
  afterEach(cleanup)

  it('lists the categories in order with how many spreads each holds', async () => {
    const api = stubApi({ 'GET /admin/spread-categories': { body: categories } })
    await mountPage(SpreadCategoriesView, { path: '/admin/spreads/categories' })

    expect(apiCalls(api)).toEqual([['GET', '/api/admin/spread-categories']])
    expect(pageTitle()).toBe('Spread Categories')
    expect(document.body.textContent).toContain(
      'A new or approved spread goes into the first unless you choose another.',
    )
    expect(rows()).toEqual([
      ['General', '2 spreads'],
      ['Love & relationships', '1 spread'],
      ['Career', '0 spreads'],
    ])
  })

  it('leads back to the spread list', async () => {
    stubApi({ 'GET /admin/spread-categories': { body: categories } })
    await mountPage(SpreadCategoriesView, { path: '/admin/spreads/categories' })

    expect(link('Back to Spreads').getAttribute('href')).toBe('/admin/spreads')
  })

  it('shows each change as the server saved it', async () => {
    const shadowWork = { category_id: 4, name: 'Shadow work', sort_order: 4, spread_count: 0 }
    const api = stubApi({
      'GET /admin/spread-categories': { body: categories },
      'POST /admin/spread-categories': { status: 201, body: shadowWork },
      'PATCH /admin/spread-categories/4': { body: { ...shadowWork, name: 'Shadows' } },
      'DELETE /admin/spread-categories/3': { status: 204 },
    })
    await mountPage(SpreadCategoriesView, { path: '/admin/spreads/categories' })
    api.mockClear()

    await typeInto(labeled('Add a category'), 'Shadow work')
    await click(button('Add'))
    expect(rows().at(-1)).toEqual(['Shadow work', '0 spreads'])

    await click(button('Rename Shadow work'))
    await typeInto(labeled('New name for Shadow work'), 'Shadows')
    await click(button('Save'))
    expect(rows().at(-1)).toEqual(['Shadows', '0 spreads'])

    await click(button('Remove Career'))
    await answerConfirm('confirm')
    expect(rows().map(([name]) => name)).toEqual(['General', 'Love & relationships', 'Shadows'])
    expect(apiCalls(api).map(([method]) => method)).toEqual(['POST', 'PATCH', 'DELETE'])
  })

  it('starts a second move from the first, however soon it comes', async () => {
    // As the API: it answers with the order it was sent.
    let order = categories
    const api = stubApi({
      'GET /admin/spread-categories': () => ({ body: order }),
      'PUT /admin/spread-categories/order': (body) => {
        const { category_ids: ids } = body as { category_ids: number[] }
        order = ids.flatMap((id) => categories.filter((c) => c.category_id === id))
        return { body: order }
      },
    })
    await mountPage(SpreadCategoriesView, { path: '/admin/spreads/categories' })
    const release = holdAnswer(api, 'PUT /admin/spread-categories/order')

    await click(button('Move Career up'))
    // Pressed again before the first has been answered: not a second request.
    await click(button('Move Career up'))
    release()
    await soon(() => expect(rows()[1]?.[0]).toBe('Career'))
    button('Move Career up').click()
    await soon(() => expect(rows()[0]?.[0]).toBe('Career'))

    expect(rows().map(([name]) => name)).toEqual(['Career', 'General', 'Love & relationships'])
    expect(apiCalls(api).filter(([method]) => method === 'PUT')).toHaveLength(2)
  })

  it("shows the server's reason when a category it thought empty still holds a spread", async () => {
    const reason = '“Career” still holds 1 spread. Move it to another category first.'
    const api = stubApi({
      'GET /admin/spread-categories': { body: categories },
      'DELETE /admin/spread-categories/3': { status: 409, body: problem(reason) },
    })
    await mountPage(SpreadCategoriesView, { path: '/admin/spreads/categories' })
    await click(button('Remove Career'))
    api.mockClear()

    await answerConfirm('confirm')

    expect(apiCalls(api)).toEqual([['DELETE', '/api/admin/spread-categories/3']])
    expect(toasts()).toEqual([reason])
    expect(rows()).toHaveLength(3)
  })

  it('drops to the login page when the session has expired', async () => {
    stubApi({ 'GET /admin/spread-categories': { status: 401, body: problem('Unauthorized') } })
    const { router } = await mountPage(SpreadCategoriesView, { path: '/admin/spreads/categories' })

    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('login'), lazyLoad)
    expect(useUser().currentUser.value).toBeNull()
  })
})
