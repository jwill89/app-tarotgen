// Some checks run in the page itself.
/// <reference lib="dom" />
import type { Page, Route } from '@playwright/test'
import { expect, test } from './fixtures.ts'
import { watchForBreakage } from './breakage.ts'
import { adminAccount, seededReading } from './env.ts'

/**
 * What goes wrong around the app rather than in it, on the built app: a new tab
 * that doesn't know who is signed in, files a deploy has replaced, a slow or lost
 * answer, a session that ended, storage the browser blocks. Each must leave the
 * person somewhere they can go on from. What a page does with each refusal is its
 * own spec's (src/__tests__); here is what needs a real browser.
 */

/** Sign the browser in, by the API: the sign-in form is the smoke spec's. */
async function signIn(page: Page): Promise<void> {
  const answer = await page.request.post('/api/auth/login', { data: adminAccount() })
  expect(answer.ok()).toBe(true)
}

/** Draw a reading by the API, for whoever the browser is signed in as. */
async function draw(page: Page, cards: number): Promise<string> {
  const answer = await page.request.post('/api/readings/generate', {
    data: { deck_id: 1, number_of_cards: cards },
  })
  expect(answer.ok()).toBe(true)
  const { reading_id: id } = (await answer.json()) as { reading_id: string }
  return id
}

const title = (page: Page, name: string) =>
  page.getByRole('heading', { level: 1, name, exact: true })
const missing = (route: Route) => route.fulfill({ status: 404 })

/** The code of the page at `path`, by what loading that page alone fetches. */
async function filesOnlyOn(page: Page, path: string): Promise<string[]> {
  const fetched = async (address: string) => {
    const files = new Set<string>()
    const note = (request: { url(): string }) => files.add(request.url())
    page.on('request', note)
    await page.goto(address, { waitUntil: 'networkidle' })
    page.off('request', note)
    return files
  }
  const shared = await fetched('/')
  const own = [...(await fetched(path))].filter(
    (url) => /\/_app\/.*\.js$/.test(url) && !shared.has(url),
  )
  expect(own).not.toEqual([])
  return own
}

test.describe('a new tab', () => {
  test('opens the account page a signed-in reader asked for', async ({ page, context }) => {
    await signIn(page)
    const tab = await context.newPage()
    const problems = watchForBreakage(tab)

    await tab.goto('/account/settings')

    await expect(title(tab, 'Account Settings')).toBeVisible()
    await expect(tab).toHaveURL(/\/account\/settings$/)
    expect(problems).toEqual([])
  })

  test('waits out one lost session check rather than asking for a login', async ({ page }) => {
    await signIn(page)
    await page.route('**/api/auth/me', (route) => route.abort(), { times: 1 })

    await page.goto('/account/settings')

    await expect(title(page, 'Account Settings')).toBeVisible()
  })

  test("fills the contact form in once a slow answer says who's there", async ({ page }) => {
    await signIn(page)
    await page.route('**/api/auth/me', async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 1500))
      await route.continue()
    })

    await page.goto('/contact')
    await expect(page.getByRole('textbox', { name: 'Message' })).toBeVisible()

    await expect(page.getByRole('textbox', { name: 'Email' })).toHaveValue(adminAccount().email)
    await expect(page.getByRole('textbox', { name: 'Name' })).toHaveValue('E2E Admin')
  })
})

test.describe('after a deploy', () => {
  test('a link to a page whose file is gone loads the app afresh', async ({ page }) => {
    const gone = await filesOnlyOn(page, '/spreads')
    await page.goto('/')
    // This tab knows the old files, however often it asks; only loading the app
    // afresh finds the new ones.
    let reloaded = false
    page.on('request', (request) => {
      reloaded ||= request.isNavigationRequest()
    })
    await page.route(
      (url) => gone.includes(url.href),
      (route) => (reloaded ? route.continue() : missing(route)),
    )

    await page.getByRole('navigation').getByRole('link', { name: 'Spreads' }).click()

    await expect(title(page, 'Spreads')).toBeVisible()
    await expect(page).toHaveURL(/\/spreads$/)
    expect(reloaded).toBe(true)
  })

  test('says so when a page cannot be loaded at all, and leaves the app usable', async ({
    page,
  }) => {
    const gone = await filesOnlyOn(page, '/privacy')
    await page.goto('/')
    await page.route((url) => gone.includes(url.href), missing)

    await page.goto('/privacy')

    await expect(title(page, "TarotGen.io Couldn't Load")).toBeVisible()
    await page.unrouteAll()
    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(title(page, 'Privacy Policy')).toBeVisible()
  })

  test("offers a way out of the loading screen when the app's own file never comes", async ({
    page,
  }) => {
    await page.route(/\/_app\/index-.*\.js$/, missing)
    await page.goto('/')

    const reload = page.getByRole('link', { name: 'Reload the page' })
    await expect(reload).toBeHidden()
    // Its wait is a CSS animation, so that it needs none of the app: run it out.
    await page.evaluate(() => {
      for (const animation of document.getAnimations()) {
        if (animation instanceof CSSAnimation && animation.animationName === 'app-loading-slow') {
          animation.finish()
        }
      }
    })
    await expect(reload).toBeVisible()

    await page.unrouteAll()
    await reload.click()
    await expect(title(page, 'TarotGen.io Tarot Generator')).toBeVisible()
  })
})

test('works where the browser blocks storage', async ({ page }) => {
  const problems = watchForBreakage(page)
  await page.addInitScript(() => {
    for (const name of ['localStorage', 'sessionStorage']) {
      Object.defineProperty(window, name, {
        get() {
          throw new DOMException('Access is denied for this document.', 'SecurityError')
        },
      })
    }
  })

  await page.goto('/new')
  await expect(page.getByRole('combobox', { name: 'Deck' })).toHaveValue('Smoke Test Deck')
  await page.getByRole('button', { name: 'Generate New Draw' }).click()

  await expect(page).toHaveURL(/\/reading\/[A-Za-z0-9]+$/)
  await expect(page.getByRole('button', { name: /^Face-down card \d/ }).first()).toBeVisible()
  expect(problems).toEqual([])
})

test.describe('drawing', () => {
  test('makes one reading however often Enter is pressed', async ({ page }) => {
    let draws = 0
    await page.route('**/api/readings/generate', async (route) => {
      draws++
      await new Promise((resolve) => setTimeout(resolve, 500))
      await route.continue()
    })
    await page.goto('/new')
    await expect(page.getByRole('combobox', { name: 'Deck' })).toHaveValue('Smoke Test Deck')

    await page.getByRole('button', { name: 'Generate New Draw' }).focus()
    await page.keyboard.press('Enter')
    await page.keyboard.press('Enter')

    await expect(page).toHaveURL(/\/reading\/[A-Za-z0-9]+$/)
    expect(draws).toBe(1)
  })

  test("says a reading isn't kept when the session ended while the page was open", async ({
    page,
    context,
  }) => {
    await signIn(page)
    await page.goto('/new')
    await expect(page.getByRole('combobox', { name: 'Deck' })).toHaveValue('Smoke Test Deck')

    await context.clearCookies()
    await page.getByRole('button', { name: 'Generate New Draw' }).click()

    await expect(
      page.getByText("You'd been signed out, so this reading isn't saved to your account.", {
        exact: true,
      }),
    ).toBeVisible()
    await expect(page).toHaveURL(/\/reading\/[A-Za-z0-9]+$/)
    await expect(page.getByRole('link', { name: 'Log In' }).first()).toBeVisible()
  })
})

test.describe('on a phone', () => {
  test.use({ viewport: { width: 390, height: 800 } })

  test('the closed menu is out of reach, and opens', async ({ page }) => {
    await page.goto('/')
    const inMenu = page.getByRole('navigation').getByRole('link', { name: 'Recreate Draw' })
    await expect(title(page, 'TarotGen.io Tarot Generator')).toBeVisible()
    await expect(inMenu).toHaveCount(0)

    await page.getByRole('button', { name: 'Toggle navigation menu' }).click()
    await inMenu.click()

    await expect(title(page, 'Recreate Draw')).toBeVisible()
    await expect(inMenu).toHaveCount(0)
  })
})

test.describe('a reading', () => {
  test('can be left while it is still loading', async ({ page }) => {
    // Never answered, as on a connection that has gone quiet.
    await page.route('**/api/readings/*', () => undefined)
    await page.goto(`/reading/${seededReading()}`)
    await expect(page.getByText('Loading your reading...')).toBeVisible()

    await page.getByRole('link', { name: 'Spreads' }).click()

    await expect(page).toHaveURL('/spreads')
    await expect(page.getByText('Loading your reading...')).toHaveCount(0)
  })

  test('stays the one asked for last when an earlier one answers late', async ({ page }) => {
    const slow = await draw(page, 5)
    const wanted = seededReading()
    let held: Route | undefined
    await page.route(`**/api/readings/${slow}`, (route) => {
      held = route
    })
    const open = async (code: string) => {
      await page.getByRole('button', { name: 'View a Reading' }).click()
      await page.getByRole('dialog').getByRole('textbox', { name: 'Reading Code' }).fill(code)
      await page.getByRole('dialog').getByRole('button', { name: 'View' }).click()
      await expect(page.getByRole('dialog')).toBeHidden()
    }
    await page.goto('/privacy')

    await open(slow)
    await expect.poll(() => held).toBeDefined()
    await open(wanted)
    await expect(page.getByRole('button', { name: /^Face-down card \d/ })).toHaveCount(3)
    const answered = page.waitForResponse((response) => response.url().endsWith(slow))
    await held?.continue()
    await (await answered).finished()
    // An answer to something asked after it: the page has dealt with the late one.
    await page.evaluate(async () => {
      await (await fetch('/api/config')).text()
      await new Promise((resolve) => requestAnimationFrame(resolve))
    })

    await expect(page.getByRole('button', { name: /^Face-down card \d/ })).toHaveCount(3)
    await expect(page.getByText(wanted, { exact: true })).toBeVisible()
  })

  test('says when it could not be loaded, and tries again', async ({ page }) => {
    const id = seededReading()
    await page.route(`**/api/readings/${id}`, (route) => route.abort(), { times: 1 })

    await page.goto(`/reading/${id}`)
    await expect(
      page.getByRole('alert').filter({ hasText: "Couldn't load this reading." }),
    ).toBeVisible()
    await expect(page.getByText('Reading not found')).toHaveCount(0)

    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(title(page, 'Your Reading')).toBeVisible()
  })

  test('keeps the notes being written when the page behind the editor is clicked', async ({
    page,
  }) => {
    await signIn(page)
    const id = await draw(page, 1)
    await page.goto(`/reading/${id}`)
    await page.getByRole('button', { name: 'Edit', exact: true }).click()
    const editor = page.getByRole('dialog', { name: 'Edit Reading' })
    const notes = editor.getByRole('textbox', { name: /Reading Notes/ })
    await notes.click()
    await page.keyboard.type('What the Tower said')

    // Outside the dialog, where a stray click lands.
    await page.mouse.click(5, 300)
    const question = page.getByRole('alertdialog', { name: 'Unsaved changes' })
    await question.getByRole('button', { name: 'Keep Editing' }).click()

    await expect(question).toBeHidden()
    await expect(notes).toHaveText('What the Tower said')

    await editor.getByRole('button', { name: 'Close' }).click()
    await question.getByRole('button', { name: 'Discard Changes' }).click()
    await expect(editor).toBeHidden()
  })
})
