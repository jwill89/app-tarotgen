import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue'
import { localDay } from '@/utils/calendar'

const CHECK_INTERVAL = 30_000

/**
 * The browser's local day ("YYYY-MM-DD"), kept true on a page left open past
 * midnight: checked twice a minute, and whenever the tab comes back into view,
 * since a sleeping device runs no timers.
 *
 * @returns The day, and `checkDay` for an action that must not go by a day that
 * ended seconds ago.
 */
export function useToday(): { today: Ref<string>; checkDay: () => void } {
  const today = ref(localDay())

  function checkDay(): void {
    today.value = localDay()
  }

  let timer: ReturnType<typeof setInterval> | undefined
  onMounted(() => {
    timer = setInterval(checkDay, CHECK_INTERVAL)
    document.addEventListener('visibilitychange', checkDay)
  })
  onBeforeUnmount(() => {
    clearInterval(timer)
    document.removeEventListener('visibilitychange', checkDay)
  })

  return { today, checkDay }
}
