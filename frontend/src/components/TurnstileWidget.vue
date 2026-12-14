<script lang="ts">
// The loader lives here, not in <script setup>, which runs once per widget: in
// there, every widget would append its own copy of Cloudflare's script.
interface TurnstileApi {
  render: (el: HTMLElement, opts: Record<string, unknown>) => string
  reset: (id?: string) => void
  remove: (id?: string) => void
}

declare global {
  interface Window {
    turnstile?: TurnstileApi
  }
}

const SCRIPT_SRC = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'

/** A blocked request can hang rather than fail; this long without the script counts as failed. */
const SCRIPT_TIMEOUT = 15_000

// Load the Turnstile script once per page, shared across any widget instances.
let scriptPromise: Promise<TurnstileApi> | null = null
function loadScript(): Promise<TurnstileApi> {
  if (window.turnstile) {
    return Promise.resolve(window.turnstile)
  }
  if (scriptPromise) {
    return scriptPromise
  }

  scriptPromise = new Promise<TurnstileApi>((resolve, reject) => {
    const fail = () => {
      clearTimeout(timer)
      // Forgotten, so the next try fetches it again.
      scriptPromise = null
      reject(new Error('Failed to load Turnstile.'))
    }
    const timer = setTimeout(fail, SCRIPT_TIMEOUT)
    const script = document.createElement('script')
    script.src = SCRIPT_SRC
    script.async = true
    script.defer = true
    script.onload = () => {
      // An ad blocker can answer with an empty script that loads and does nothing.
      if (!window.turnstile) {
        fail()
        return
      }
      clearTimeout(timer)
      resolve(window.turnstile)
    }
    script.onerror = fail
    document.head.appendChild(script)
  })
  return scriptPromise
}
</script>

<script setup lang="ts">
import { toValue, onMounted, onBeforeUnmount, ref, useTemplateRef } from 'vue'
import LoadFailed from '@/components/LoadFailed.vue'
import { apiRequest } from '@/composables/apiClient'
import { endpoints } from '@/api/endpoints'

/**
 * Cloudflare Turnstile widget. Self-configuring: it fetches the public site key
 * from `/api/config` and renders only when Turnstile is enabled server-side, so
 * environments without keys (e.g. local dev) simply show nothing. When the check
 * can't load, it says so and offers to try again: the form it guards is refused
 * without it, and an empty gap wouldn't say why.
 *
 * Two-way bindings:
 *   v-model            → the challenge token (empty until solved/after expiry)
 *   v-model:enabled    → whether Turnstile is configured (lets the parent gate submit)
 *
 * Exposes reset() so the parent can clear a spent token after a failed attempt
 * (Turnstile tokens are single-use).
 */

const token = defineModel<string>({ default: '' })
const enabled = defineModel<boolean>('enabled', { default: false })

const container = useTemplateRef<HTMLDivElement>('container')
let widgetId: string | null = null

const loading = ref(false)
const failed = ref(false)

async function load(): Promise<void> {
  loading.value = true
  failed.value = !(await renderChallenge())
  loading.value = false
}

/** Whether the challenge is on screen, or the site asks for none. */
async function renderChallenge(): Promise<boolean> {
  const config = await apiRequest<{ turnstile_sitekey?: string | null } | null>(endpoints.config)
  if (!config.ok || config.data === null) {
    return false
  }
  const siteKey = config.data.turnstile_sitekey
  if (!siteKey) {
    return true
  }

  enabled.value = true

  let turnstile: TurnstileApi
  try {
    turnstile = await loadScript()
  } catch {
    return false
  }

  // Read the element now: the component may have unmounted while the script loaded.
  const el = toValue(container)
  if (!el) {
    return true
  }

  widgetId = turnstile.render(el, {
    sitekey: siteKey,
    theme: 'auto',
    callback: (t: string) => {
      token.value = t
    },
    'expired-callback': () => {
      token.value = ''
    },
    'error-callback': () => {
      token.value = ''
    },
  })
  return true
}

onMounted(load)

onBeforeUnmount(() => {
  if (widgetId && window.turnstile) {
    window.turnstile.remove(widgetId)
  }
})

function reset(): void {
  token.value = ''
  if (widgetId && window.turnstile) {
    window.turnstile.reset(widgetId)
  }
}

defineExpose({ reset })
</script>

<template>
  <div v-show="enabled || failed" class="field">
    <div ref="container"></div>
    <LoadFailed
      v-if="failed"
      message="The security check couldn't load, and this can't be sent without it. An ad blocker or your connection may be stopping it."
      :loading="loading"
      @retry="load"
    />
  </div>
</template>
