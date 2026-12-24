import { readFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

/** Where the end-to-end run's server listens, and its throwaway data directory. */
export const PORT = 8123
export const BASE_URL = `http://127.0.0.1:${String(PORT)}`
export const DATA_DIR = join(tmpdir(), 'tarotgen-e2e')

/** The same for the attack on the API (api.attack.ts), apart so the two can run at once. */
export const ATTACK_PORT = 8124
export const ATTACK_URL = `http://127.0.0.1:${String(ATTACK_PORT)}`
export const ATTACK_DATA_DIR = join(tmpdir(), 'tarotgen-attack')

/** The two ordinary accounts the attack signs up, neither of whom may see the other's things. */
export const READERS = [
  { name: 'reader', email: 'e2e-reader@tarotgen.test' },
  { name: 'neighbor', email: 'e2e-neighbor@tarotgen.test' },
]

/** What server/prepare.php seeded, as it writes it beside the database. */
interface Seeded {
  /** The admin account's sign-in. */
  email: string
  password: string
  /** A guest's reading in the seeded spread. */
  reading: string
}

function seeded(dataDir = DATA_DIR): Seeded {
  return JSON.parse(readFileSync(join(dataDir, 'e2e.json'), 'utf8')) as Seeded
}

/** The seeded admin account. */
export function adminAccount(dataDir?: string): { email: string; password: string } {
  const { email, password } = seeded(dataDir)
  return { email, password }
}

/** The id of the seeded guest reading, for its /reading/{id} page. */
export function seededReading(): string {
  return seeded().reading
}
