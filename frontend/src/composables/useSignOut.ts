import { useRouter } from 'vue-router'
import { useToasts } from './useToasts'
import { useUser } from './useUser'

/**
 * The Log Out buttons: end the session and go home. When the server couldn't
 * end it the reader stays signed in and is told so, since leaving would look
 * like being signed out on a device that still isn't.
 */
export function useSignOut() {
  const router = useRouter()
  const { logout } = useUser()
  const toasts = useToasts()

  async function signOut(): Promise<void> {
    const res = await logout()
    if (!res.ok) {
      toasts.error(`You're still logged in. ${res.error ?? ''}`.trim())
      return
    }
    void router.push({ name: 'home' })
  }

  return { signOut }
}
