import { endpoints } from '@/api/endpoints'
import { apiRequest, sendJson, type ApiResult } from './apiClient'

export interface ContactMessage {
  name: string
  email: string
  message: string
}

const RATE_LIMITED = 'You have submitted too many messages recently. Please try again later.'
const SEND_FAILED = 'Failed to send your message. Please try again.'

/**
 * Sending the contact form. Kept out of ContactView so the tests exercise the
 * real request and response handling, not a copy of it. Every failure — server
 * message, rate limit, network — comes back with a user-ready `error`, beside the
 * fields the server refused; this never throws.
 *
 * `turnstileToken` is the solved Turnstile challenge, which the server requires
 * whenever Turnstile is configured (empty otherwise), as sign-in does.
 */
export function useContact() {
  async function sendMessage(
    msg: ContactMessage,
    turnstileToken = '',
  ): Promise<ApiResult<unknown>> {
    const res = await apiRequest(
      endpoints.contacts,
      sendJson('POST', {
        name: msg.name.trim(),
        email: msg.email.trim(),
        message: msg.message.trim(),
        turnstile_token: turnstileToken,
      }),
      SEND_FAILED,
    )

    return !res.ok && res.status === 429 ? { ...res, error: RATE_LIMITED } : res
  }

  return { sendMessage }
}
