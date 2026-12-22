import { expect, test as base } from '@playwright/test'
import { watchSecurity } from '../../shared/test/e2e/security.js'

/**
 * The suite's `test`: every answer from the site, pages and API alike, is held to the
 * shared security check: its headers, what it names of the server, and its cookies.
 */
export const test = base.extend<{ security: undefined }>({
  security: [
    async ({ page, baseURL }, use) => {
      const watch = watchSecurity(page, { origin: baseURL })
      await use(undefined)
      expect(await watch.problems()).toEqual([])
    },
    { auto: true },
  ],
})

export { expect }
