import { apiRequest } from '@/composables/apiClient'
import { endpoints } from '@/api/endpoints'
import { STORAGE_KEYS } from '@/constants'
import { session } from './storage'

/** A second failure this soon after a reload means reloading doesn't help. */
const RELOAD_WINDOW = 30_000

interface Reload {
  path: string
  at: number
}

/**
 * Open a page whose code couldn't be fetched by loading the whole app afresh at
 * its address, which picks up the files a deploy has put in place of this tab's.
 * Only once per page, and only while the server answers: offline, the browser's
 * own error page would replace one that still works.
 *
 * @returns Whether the app is reloading. When not, the caller says what failed.
 */
export async function reloadInto(path: string): Promise<boolean> {
  const last = session.get<Reload | null>(STORAGE_KEYS.pageReload, null)
  if (last?.path === path && Date.now() - last.at < RELOAD_WINDOW) {
    return false
  }

  const reached = await apiRequest(endpoints.config)
  if (!reached.ok) {
    return false
  }

  const reload: Reload = { path, at: Date.now() }
  session.set(STORAGE_KEYS.pageReload, reload)
  // Where the browser blocks storage nothing would stop a second reload, or a tenth.
  if (session.get<Reload | null>(STORAGE_KEYS.pageReload, null)?.at !== reload.at) {
    return false
  }
  window.location.assign(path)
  return true
}
