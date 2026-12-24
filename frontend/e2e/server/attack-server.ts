/**
 * The API for the attack on it (playwright.api.config.ts), on one port. PHP's built-in
 * server takes one request at a time, too few for thousands in a minute, so this starts
 * several over one database and hands each connection to the next. They then write at
 * once, as production's processes do.
 */
import { spawn } from 'node:child_process'
import { openSync } from 'node:fs'
import net from 'node:net'
import { join } from 'node:path'
import { setTimeout as sleep } from 'node:timers/promises'
import { ATTACK_DATA_DIR, ATTACK_PORT, READERS } from '../env.ts'

const HOST = '127.0.0.1'
const ports = Array.from({ length: 8 }, (_, i) => ATTACK_PORT + 1 + i)

const settings = {
  // Xdebug, where it is installed, makes each request take several times as long.
  'xdebug.mode': 'off',
  // As in production. The router turns a warning into a 500, which the attack reports.
  display_errors: '0',
  error_reporting: '-1',
  expose_php: '0',
  // Where the rate limiters count: the run's own folder, so another run's counts don't tell.
  sys_temp_dir: join(ATTACK_DATA_DIR, 'tmp'),
}

const env = {
  ...process.env,
  TAROT_DATA_DIR: ATTACK_DATA_DIR,
  // Nothing may leave this machine: no mail, no Google and no Turnstile, whatever the shell
  // that starts the run has set.
  SMTP_HOST: '',
  GOOGLE_CLIENT_ID: '',
  CLOUDFLARE_TURNSTILE_SITEKEY: '',
  // The admin would delete the other accounts part way, and with them their sessions.
  PROTECTED_ADMIN_EMAILS: READERS.map(({ email }) => email).join(','),
}

/** Whether something takes connections on the port. */
function listens(port: number): Promise<boolean> {
  return new Promise((resolve) => {
    const probe = net.connect(port, HOST)
    probe.on('connect', () => {
      probe.destroy()
      resolve(true)
    })
    probe.on('error', () => {
      resolve(false)
    })
  })
}

for (const port of ports) {
  const log = openSync(join(ATTACK_DATA_DIR, `server-${String(port)}.log`), 'w')
  const server = spawn(
    'php',
    [
      ...Object.entries(settings).flatMap(([name, value]) => ['-d', `${name}=${value}`]),
      ...['-S', `${HOST}:${String(port)}`, '-t', import.meta.dirname],
      join(import.meta.dirname, 'attack-router.php'),
    ],
    { env, stdio: ['ignore', log, log] },
  )
  server.on('exit', () => {
    console.error(
      `PHP's server on ${String(port)} ended, perhaps as the port is taken; its log is in ${ATTACK_DATA_DIR}.`,
    )
    process.exit(1)
  })
}
for (const port of ports) {
  while (!(await listens(port))) {
    await sleep(50)
  }
}

let turn = 0
net
  .createServer((client) => {
    const php = net.connect({
      host: HOST,
      port: ports[turn++ % ports.length] ?? ATTACK_PORT + 1,
      // On from the address it came from, which is what the rate limits count by.
      localAddress: client.remoteAddress,
    })
    client.pipe(php).pipe(client)
    client.on('error', () => php.destroy())
    php.on('error', () => client.destroy())
  })
  .listen(ATTACK_PORT, HOST)
