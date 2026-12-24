import { defineConfig } from '@playwright/test'
import { ATTACK_DATA_DIR, ATTACK_URL } from './e2e/env.ts'
import e2e from './playwright.config.ts'

// The attack on the API (e2e/api.attack.ts, `npm run test:api`): the API alone on a server
// and a database of its own, new each run, and no browser and no build of the SPA. On its
// own, since what it leaves behind is made up.
export default defineConfig({
  ...e2e,
  testMatch: '*.attack.ts',
  timeout: 300_000,
  retries: 0,
  // Playwright empties this folder as it starts, and the end-to-end run's traces are in the other.
  outputDir: 'test-results/api',
  webServer: {
    command: `php e2e/server/prepare.php "${ATTACK_DATA_DIR}" ${ATTACK_URL} --api-only && node e2e/server/attack-server.ts`,
    url: `${ATTACK_URL}/api/config`,
    reuseExistingServer: false,
    timeout: 60_000,
  },
})
