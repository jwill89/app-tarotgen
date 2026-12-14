import { describe, it, expect, beforeEach } from 'vitest'
import { nextTick } from 'vue'
import { useFormErrors } from '@/composables/useFormErrors'
import type { ProblemFieldError } from '@/types'
import { problemBody } from './helpers/api'

const refusal = (detail: string, errors?: ProblemFieldError[], status = 422) => ({
  ok: false as const,
  status,
  data: problemBody(status, detail, errors ? { errors } : {}),
  error: detail,
  networkError: false,
})

describe('useFormErrors', () => {
  const form = () => useFormErrors({ name: 'the-name', email: 'the-email' })

  beforeEach(() => {
    document.body.innerHTML = '<input id="the-name"><input id="the-email">'
  })

  it('shows what is missing beside each field, and goes to the first', async () => {
    const { check, errors, control } = form()

    expect(check({ name: false, email: 'Enter an email address.' })).toBe(false)
    await nextTick()

    expect(errors.value).toEqual({ email: 'Enter an email address.' })
    expect(control('email')).toEqual({
      id: 'the-email',
      'aria-invalid': 'true',
      'aria-describedby': 'the-email-error',
    })
    expect(control('name')['aria-invalid']).toBeUndefined()
    expect(document.activeElement?.id).toBe('the-email')
  })

  it('clears earlier messages once the form is right', () => {
    const { check, showRefusal, errors, formError } = form()
    showRefusal(refusal('The server is down.', undefined, 503))
    check({ name: 'Enter a name.' })

    expect(check({ name: false, email: false })).toBe(true)
    expect(errors.value).toEqual({})
    expect(formError.value).toBe('')
  })

  it("puts a refused field's message beside it, and says it only there", async () => {
    const { showRefusal, errors, formError } = form()

    showRefusal(
      refusal('That address is taken.', [
        { message: 'That address is taken.', location: 'body.email' },
      ]),
    )
    await nextTick()

    expect(errors.value).toEqual({ email: 'That address is taken.' })
    expect(formError.value).toBe('')
    expect(document.activeElement?.id).toBe('the-email')
  })

  it('shows the reason by the button when a field it names is not on the form', () => {
    const { showRefusal, errors, formError } = form()

    showRefusal(
      refusal('Two things need fixing.', [
        { message: 'Enter a name.', location: 'body.name' },
        { message: 'Card 3 needs a name.', location: 'body.cards[2].name' },
      ]),
    )

    expect(errors.value).toEqual({ name: 'Enter a name.' })
    expect(formError.value).toBe('Two things need fixing.')
  })

  it('shows any other failure by the button', () => {
    const { showRefusal, errors, formError } = form()

    showRefusal(refusal('That name is taken.', undefined, 409))

    expect(errors.value).toEqual({})
    expect(formError.value).toBe('That name is taken.')
  })
})
