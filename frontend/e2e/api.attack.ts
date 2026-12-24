import { createHash, randomBytes } from 'node:crypto'
import { mkdir, writeFile } from 'node:fs/promises'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { attackApi } from '../../shared/test/e2e/api.js'
import { ATTACK_DATA_DIR, ATTACK_URL, READERS, adminAccount } from './env.ts'

/** The headers that carry a session. */
type Session = Record<string, string>

const api = `${ATTACK_URL}/api`

/** Asks the API for something it must do, and gives its answer. */
async function done(method: string, at: string, body?: object, session: Session = {}) {
  const answer = await fetch(`${api}${at}`, {
    method,
    headers: { ...session, 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  expect(answer.ok, `${method} ${at}: ${String(answer.status)}`).toBe(true)
  return answer
}

/** The same, for what the answer holds. */
async function told<T>(...ask: Parameters<typeof done>): Promise<T> {
  return (await (await done(...ask)).json()) as T
}

async function signIn(email: string, password: string): Promise<Session> {
  const answer = await done('POST', '/auth/login', { email, password })
  return { Cookie: answer.headers.getSetCookie().at(-1)?.split(';')[0] ?? '' }
}

/** Signs up, and gives the token that activates the account, in the answer as no mail is sent. */
async function register(name: string, email: string) {
  const account = { email, display_name: `E2E ${name}` }
  const { activation_link: link } = await told<{ activation_link: string }>(
    'POST',
    '/auth/register',
    account,
  )
  return new URL(link).searchParams.get('token')
}

/** What a plugin sends the browser with to be linked, and the secret it redeems the code with. */
const verifier = randomBytes(32).toString('base64url')
const linking = {
  code_challenge: createHash('sha256').update(verifier).digest('base64url'),
  redirect_uri: 'http://127.0.0.1:9/callback',
}

async function linkPlugin(session: Session) {
  const back = await told<{ redirect_uri: string }>('POST', '/plugin/authorize', linking, session)
  const code = new URL(back.redirect_uri).searchParams.get('code')
  await done('POST', '/plugin/token', { code, code_verifier: verifier })
}

const spread = { name: 'One card', positions: [{ order: 1 }] }

/** What an account has that the others may not reach, by id. */
interface Belongings {
  readings: string[]
  spreads: number[]
  tokens: number[]
}

/** How many of a thing the run starts with, since the attack deletes some as it goes. */
const SEVERAL = 4

/** Gives an account several of each thing it can have. */
async function fill(session: Session): Promise<Belongings> {
  const readings: string[] = []
  const spreads: number[] = []
  for (let n = 0; n < SEVERAL; n++) {
    const reading = await told<{ reading_id: string }>('POST', '/readings/generate', {}, session)
    readings.push(reading.reading_id)
    const own = await told<{ user_spread_id: number }>('POST', '/account/spreads', spread, session)
    spreads.push(own.user_spread_id)
    await linkPlugin(session)
  }
  const linked = await told<{ id: number }[]>('GET', '/account/tokens', undefined, session)
  return { readings, spreads, tokens: linked.map(({ id }) => id) }
}

/** Decks to draw from and spreads to draw in, as an admin adds them, and spreads sent in for one to judge. */
async function fillLibrary(admin: Session) {
  const decks: number[] = []
  const spreads: number[] = []
  for (let n = 0; n < 3 * SEVERAL; n++) {
    const name = `Attacked deck ${String(n)}`
    const deck = await told<{ deck_id: number }>('POST', '/admin/decks', { name }, admin)
    await done('PATCH', `/admin/decks/${String(deck.deck_id)}`, { usable: true }, admin)
    decks.push(deck.deck_id)
    const added = await told<{ spread_id: number }>('POST', '/admin/spreads', spread, admin)
    spreads.push(added.spread_id)
  }
  for (let n = 0; n < SEVERAL; n++) {
    await done('POST', '/spreads', spread)
  }
  const sent = await told<{ pending_id: number }[]>(
    'GET',
    '/admin/pending-spreads',
    undefined,
    admin,
  )
  return { decks, spreads, pending: sent.map((one) => one.pending_id) }
}

/** A reported card and its scan, one gray pixel, for its web images to be made from again. */
async function reportCard() {
  const folder = path.join(ATTACK_DATA_DIR, 'decks', '1')
  await mkdir(folder, { recursive: true })
  const pixel =
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAACklEQVR4nGNoAAAAggCBd81ytgAAAABJRU5ErkJggg=='
  await writeFile(path.join(folder, 'Card_0001.png'), Buffer.from(pixel, 'base64'))
  await done('POST', '/card-reports', { deck_id: 1, card_id: 1, reason: 'quality' })
}

// Made-up requests to every operation of the API, as a visitor, two readers and an admin.
test('the API stands up to made-up requests', async () => {
  const { email, password } = adminAccount(ATTACK_DATA_DIR)
  const admin = await signIn(email, password)

  const readers: Record<string, Session> = {}
  const belongings: Belongings[] = []
  for (const reader of READERS) {
    const chosen = randomBytes(12).toString('hex')
    const token = await register(reader.name, reader.email)
    await done('POST', '/auth/activate', { token, password: chosen })
    const session = await signIn(reader.email, chosen)
    readers[reader.name] = session
    belongings.push(await fill(session))
  }

  // For the admin to change and delete, so the accounts the attack signs in with stay.
  const spare = ['e2e-spare@tarotgen.test', 'e2e-extra@tarotgen.test', 'e2e-third@tarotgen.test']
  for (const [n, address] of spare.entries()) {
    await register(`Spare ${String(n)}`, address)
  }
  const accounts = await told<{ user_id: number; email: string }[]>(
    'GET',
    '/admin/users',
    undefined,
    admin,
  )
  const library = await fillLibrary(admin)
  await reportCard()

  const today = new Date().toISOString().slice(0, 10)
  const problems = await attackApi({
    spec: path.resolve(import.meta.dirname, '../../backend/openapi.json'),
    url: api,
    // What a browser sends by itself, and the API checks before a write.
    headers: { Origin: ATTACK_URL },
    users: { visitor: {}, ...readers, admin },
    peers: Object.keys(readers),
    cookies: { '__Host-tarotgen': 'tarotgen' },
    endsSession: [
      'POST /auth/logout',
      'POST /account/change-password',
      'POST /account/sessions/end-others',
      'DELETE /account',
    ],
    knownValues: {
      'path.reading_id': belongings.flatMap(({ readings }) => readings),
      'path.user_spread_id': belongings.flatMap(({ spreads }) => spreads),
      'path.id': belongings.flatMap(({ tokens }) => tokens),
      'path.user_id': accounts.filter((a) => spare.includes(a.email)).map((a) => a.user_id),
      'path.report_id': [1],
      'path.pending_id': library.pending,
      'body.deck_id': library.decks,
      'body.spread_id': library.spreads,
      'body.day': [today],
      'query.month': [today.slice(0, 7)],
      'body.code_challenge': [linking.code_challenge],
      'body.redirect_uri': [linking.redirect_uri],
    },
    allow: [
      {
        rule: 'object_level_authorization',
        operation: 'GET /account/card-frequency',
        reason: 'On a deck neither reader has drawn from, both have the same empty tally.',
      },
    ],
    seconds: Number(process.env.ATTACK_SECONDS ?? 60),
    seed: Number(process.env.ATTACK_SEED ?? 1),
  })
  expect(problems).toEqual([])
})
